<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Backup\Agent\BackupAgent;
use Hilos\Core\Analytics\VisitRestore;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;

use Closure;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\ProtectedMode\FakeClusterInitiatorRelay;
use Hilos\Tests\Unit\ProtectedMode\FakeProtectedModeMesh;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\DbSyncSink;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\DTO\AgentMessageDTOInterface;
use Hilos\Core\Agent\Exception\NoSuitableWorkerException;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Database\DTO\ReHydrateVerdict;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\ProtectedMode\VisitRestoreMark;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\Row\RtRowDescriptor;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Server\AwaitingWorkerAgent;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Client\WorkerVisitDispatch;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

require_once __DIR__ . '/ProtectedMode/ClusterProtectedModeTest.php';

/**
 * Unit tests for the protected-mode freeze gate in WorkerServer (HIL-522).
 *
 * The freeze stops this node's agents, and before the gate any inbound signal started them
 * straight back up mid-restore. The gate refuses every start but the initiator's for as long
 * as the row is not inactive, and refuses quietly: a signal to a frozen agent is dropped
 * rather than turned into an exception the daemon would record as a refused start (HIL-999).
 */
final class WorkerServerProtectedModeGateTest extends TestCase
{
    private const string INITIATOR_TYPE = 'restorer';

    private const string OTHER_TYPE = 'chat';

    private const string PER_NODE_TYPE = 'presence';

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
    }

    protected function tearDown(): void
    {
        $this->bindAppClass($this->boundAppClass);
        Hilos::$rt = null;

        parent::tearDown();
    }

    /**
     * @param string $targetPhase Whether the new barrier is still collecting or already closed
     * @param ?int $nextIndex Different index of the old type, or null for a different type
     */
    #[DataProvider('changedSlaveInitiators')]
    public function testSlaveStopsThePreviousInitiatorAndResumesTheUnionOfBothActualWalks(string $targetPhase, ?int $nextIndex): void
    {
        $previousCluster = Hilos::$cluster;
        $previousRouter = Hilos::$sr;
        $previousEnv = Hilos::$env;
        Hilos::$sr = null;
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestRosterWorkerServer::class, $manager);
        $worker = new FreezeGateTestRosterWorkerClient();
        $server->addWorker($worker);
        foreach ([[self::INITIATOR_TYPE, '1'], [self::OTHER_TYPE, null],
            [HilosAgentType::HILOS_MAIL, null], [HilosAgentType::HILOS_STATUS, null]] as [$type, $index]) {
            $manager->createAndAddAgent($type, $index, 1, false)->setWorkerClient($worker);
        }
        $picture = new FreezePicture(null, null);
        $mesh = $this->followerMesh($picture);
        $applied = [];
        $mesh->method('publishFreezeApplied')->willReturnCallback(
            static function (?FreezeApplied $fact) use (&$applied): void {
                if ($fact !== null) {
                    $applied[] = [$fact->freezeId, $fact->phase];
                }
            },
        );
        $executor = $this->createMock(ProtectedModeExecutor::class);
        $executor->method('enterActivating')->willReturnCallback(static function (ProtectedModeQuiesceData $freeze) use ($server): void {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActivating($freeze, null);
            $server->stopAgentsForProtectedMode($freeze->initiatorAgentType,
                $freeze->initiatorAgentIndex === null ? null : (string)$freeze->initiatorAgentIndex);
        });
        $executor->method('importLocalFreeze')->willReturnCallback(static function (?LocalFreezeState $target): void {
            Hilos::$rt->hilosProtectedModeRuntime->actions->importLocalFreeze($target);
        });
        $executor->method('catchUpLocalDatabase')->willReturnCallback(static function (Closure $done): void {
            $done(new ReHydrateVerdict(null, null, true, []));
        });
        $executor->method('enterVerifying')->willReturnCallback(static function () use ($server): void {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying();
            $server->resumeAgentsForProtectedMode();
        });
        $coordinator = new ClusterProtectedMode('local', $mesh, $executor);
        Hilos::$cluster->registerProtectedMode($coordinator);
        $receive = static function (ProtectedModeQuiesceData $descriptor, string $phase, ?string $released = null) use (
            $coordinator, &$picture,
        ): void {
            $target = new FreezeTarget($phase, StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
                $phase !== StateProtectedModeRuntime::PHASE_ACTIVATING, ['leader', 'local'], $descriptor,
                $phase === StateProtectedModeRuntime::PHASE_VERIFYING ? new FreezeWindow([], [], null) : null,
            );
            $intent = new FreezeIntent(1, $target, [], []);
            $picture = new FreezePicture($released === null ? $intent : $intent->withRelease($released, $target), null);
            $coordinator->onFreezeTopicChanged();
            $coordinator->tickSlaveSync(100);
        };
        try {
            $first = new ProtectedModeQuiesceData('restore', self::INITIATOR_TYPE, 1, 'local', null, 'f1:issuer:1');
            $receive($first, StateProtectedModeRuntime::PHASE_ACTIVATING);
            $this->assertSame([], $applied);
            $this->passes($server, 1);
            $coordinator->tickSlaveSync(100);
            $this->assertSame([self::OTHER_TYPE], $worker->stopped);
            $this->assertSame([[$first->freezeId, StateProtectedModeRuntime::PHASE_ACTIVATING]], $applied);
            $receive($first, StateProtectedModeRuntime::PHASE_ACTIVE);

            $next = new ProtectedModeQuiesceData('restore', $nextIndex === null ? self::PER_NODE_TYPE : self::INITIATOR_TYPE,
                $nextIndex, 'local', null, 'f1:issuer:2');
            $applied = [];
            $receive($next, $targetPhase, $first->freezeId);
            $receive($next, $targetPhase, $first->freezeId);
            $this->assertSame([], $applied);
            $this->assertTrue($manager->hasAgent(self::INITIATOR_TYPE . ':1'), 'The old exception runs until the next stop step');
            $this->passes($server, 1);
            $coordinator->tickSlaveSync(100);
            $this->assertSame([self::OTHER_TYPE, self::INITIATOR_TYPE . ':1'], $worker->stopped);
            $this->assertFalse($manager->hasAgent(self::INITIATOR_TYPE . ':1'));
            $this->assertSame([self::OTHER_TYPE, self::INITIATOR_TYPE . ':1'], $server->getProtectedModeStoppedAgents());
            $this->assertSame([[$next->freezeId, $targetPhase]], $applied);
            $this->assertTrue($manager->hasAgent(HilosAgentType::HILOS_MAIL));
            $this->assertTrue($manager->hasAgent(HilosAgentType::HILOS_STATUS));

            $normalized = $next->withFreezeId('f1:issuer:3');
            $receive($normalized, $targetPhase, $first->freezeId);
            $this->passes($server, 1);
            $coordinator->tickSlaveSync(100);
            $this->assertSame([self::OTHER_TYPE, self::INITIATOR_TYPE . ':1'], $worker->stopped, 'Same-initiator refreeze retains the walk');
            $applied = [];
            $receive($normalized, StateProtectedModeRuntime::PHASE_VERIFYING, $first->freezeId);
            $this->assertSame([], $applied);
            $this->passes($server, 2);
            $coordinator->tickSlaveSync(100);
            $this->assertSame([self::OTHER_TYPE, self::INITIATOR_TYPE . ':1'], $worker->started);
            $this->assertSame([[$normalized->freezeId, StateProtectedModeRuntime::PHASE_VERIFYING]], $applied);
        } finally {
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $previousRouter;
            Hilos::$env = $previousEnv;
            RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        }
    }

    /** @return iterable<string, array{string, ?int}> Changes of either part of the excluded identity */
    public static function changedSlaveInitiators(): iterable
    {
        foreach ([StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::PHASE_ACTIVE] as $phase) {
            yield $phase . '-type' => [$phase, null];
            yield $phase . '-index' => [$phase, 2];
        }
    }

    public function testAFrozenNodeRefusesAStartFromAnyoneButTheInitiator(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);

        // No exception: the gate returns before worker selection.
        $server->startAgentPublic(self::OTHER_TYPE);

        $this->assertFalse(
            $manager->hasAgent(self::OTHER_TYPE),
            'A refused start must leave no agent record behind.',
        );
    }

    public function testTheInitiatorAgentStillStartsDuringTheFreeze(): void
    {
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, new FreezeGateTestAgentManagerDaemon());
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, 7);

        // Passing the gate reaches worker selection, which has no workers registered.
        $this->expectException(NoSuitableWorkerException::class);
        $server->startAgentPublic(self::INITIATOR_TYPE, '7');
    }

    public function testEveryFrozenPhaseRefusesAStartFromAnyoneButTheInitiator(): void
    {
        foreach (
            [
                StateProtectedModeRuntime::PHASE_ACTIVATING,
                StateProtectedModeRuntime::PHASE_ACTIVE,
                StateProtectedModeRuntime::PHASE_DEACTIVATING,
            ] as $phase
        ) {
            $manager = new FreezeGateTestAgentManagerDaemon();
            $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
            $this->freeze($phase, self::INITIATOR_TYPE, null);

            $server->startAgentPublic(self::OTHER_TYPE);

            $this->assertFalse($manager->hasAgent(self::OTHER_TYPE), $phase);
        }
    }

    public function testTheVerificationWindowLetsEveryAgentStartAgain(): void
    {
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, new FreezeGateTestAgentManagerDaemon());
        $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null);

        // The window exists to bring the agents back for the verifier to look at, so the gate
        // that refuses every other non-inactive phase has to open here. Passing it reaches
        // worker selection, which has no workers registered.
        $this->expectException(NoSuitableWorkerException::class);
        $server->startAgentPublic(self::OTHER_TYPE);
    }

    public function testTheGateIsTransparentWhileTheModeIsInactive(): void
    {
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, new FreezeGateTestAgentManagerDaemon());
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);

        $this->expectException(NoSuitableWorkerException::class);
        $server->startAgentPublic(self::OTHER_TYPE);
    }

    public function testTheGateIsTransparentWithoutARuntimeContext(): void
    {
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, new FreezeGateTestAgentManagerDaemon());
        Hilos::$rt = null;

        // A project with no runtime context cannot enter the mode, so there is no freeze to hold.
        $this->expectException(NoSuitableWorkerException::class);
        $server->startAgentPublic(self::OTHER_TYPE);
    }

    public function testTheGateIsTransparentWhenTheFreezeRowIsNotMounted(): void
    {
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, new FreezeGateTestAgentManagerDaemon());
        Hilos::$rt = new FreezeGateTestRtContext();

        $this->expectException(NoSuitableWorkerException::class);
        $server->startAgentPublic(self::OTHER_TYPE);
    }

    public function testAFreezeWithNoRecordedInitiatorRefusesEveryone(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, null, null);

        // An unknown initiator must read as "nobody may start", never as "everybody may".
        $server->startAgentPublic(self::INITIATOR_TYPE);

        $this->assertFalse($manager->hasAgent(self::INITIATOR_TYPE));
    }

    public function testTheGateHoldsInActivatingAndInDeactivating(): void
    {
        // A follower quiesces to activating and stands there until its leader's word; deactivating
        // is the wind-down, where pages are still shut. A gate open in either reopens this defect.
        foreach ([StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::PHASE_DEACTIVATING] as $phase) {
            $manager = new FreezeGateTestAgentManagerDaemon();
            $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
            $this->freeze($phase, self::INITIATOR_TYPE, null);

            $server->startAgentPublic(self::OTHER_TYPE);

            $this->assertFalse($manager->hasAgent(self::OTHER_TYPE), "Phase {$phase} must refuse a non-initiator start.");
        }
    }

    public function testASignalToAFrozenAgentIsDroppedInsteadOfThrowing(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);

        // Without the check in sendSignalToAgent() the gate would surface as
        // AgentNotFoundException, which the daemon records as a refused start - a card to the
        // project and an error page to the asker, for what is protected mode's own answer.
        $server->sendSignalToAgent(self::OTHER_TYPE, null, new DaemonAgentMessageDTO(self::OTHER_TYPE, $this->noopSignal()));

        $this->assertFalse($manager->hasAgent(self::OTHER_TYPE));
    }

    public function testFreezeReturnsRefusalsToAgentsAndCommandsAndLeavesPageAndHttpQuiet(): void
    {
        $previousRouter = Hilos::$sr;
        try {
            $master = new class extends DaemonManager {
                public array $failures = [];

                protected function createSignalRouter(): SignalRouter
                {
                    return new SignalRouter();
                }

                protected function createAgentManagerDaemon(): AgentManagerDaemon
                {
                    return new FreezeGateTestAgentManagerDaemon();
                }

                protected function onContainedFailure(ContainedFailure $failure): void
                {
                    $this->failures[] = $failure;
                }
            };
            $roster = $master->getAgentManagerDaemon();
            $server = $this->buildServer(FreezeGateTestWorkerServer::class, $roster);
            $master->registerServer($server);
            $sender = new LocalSignalRefusalTestSender($server, $roster);
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);

            $server->sendSignalToAgent(self::OTHER_TYPE, null, new DaemonAgentMessageDTO(self::OTHER_TYPE, new SignalDTO(
                new SignalSource(SignalSource::AGENT, LocalSignalRefusalTestSender::TYPE, LocalSignalRefusalTestSender::INDEX),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('frozen-push'), new SignalData([]),
            ), senderAgentId: LocalSignalRefusalTestSender::ID, localSend: $sender->newSend()));
            self::assertCount(1, $sender->frames());
            $frame = $sender->frames()[0];
            self::assertInstanceOf(DaemonAgentSignalOutcomeDTO::class, $frame);
            self::assertSame(DeliveryRefusalReason::StartRefused, $frame->refusal->reason);
            self::assertSame('frozen-push', $frame->signalName);
            self::assertSame(self::OTHER_TYPE, $frame->addressee);

            $server->sendSignalToAgent(self::OTHER_TYPE, null, new DaemonAgentMessageDTO(self::OTHER_TYPE, new SignalDTO(
                new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::COMMAND_REQUEST), new SignalName('inspect'),
                new CommandRequestDTO('frozen-command', 'inspect'),
            )));
            $reply = Hilos::$sr->getNextQueuedSignal()?->data;
            self::assertInstanceOf(CommandReplyDTO::class, $reply);
            self::assertSame('frozen-command', $reply->correlationId);
            self::assertSame(
                'Protected mode holds this node; the agent that answers inspect is not started',
                $reply->payload[CommandConstants::FIELD_MESSAGE],
            );

            $server->sendSignalToAgent(self::OTHER_TYPE, null, new DaemonAgentMessageDTO(self::OTHER_TYPE, new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE), new SignalName('room'),
                new WebSocketPageSubscribeSignalDTO('frozen-page', 'room', deliveryId: 'attempt'),
            )));
            $server->sendSignalToAgent(self::OTHER_TYPE, null, new DaemonAgentMessageDTO(self::OTHER_TYPE, new SignalDTO(
                new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::HTTP_REQUEST), new SignalName('/room'),
                new HttpRequestDTO('frozen-http', HttpConstants::METHOD_GET, '/room', [], null, null),
            )));
            $server->sendSignalToAgent(self::OTHER_TYPE, null, new DaemonAgentMessageDTO(self::OTHER_TYPE, new SignalDTO(
                new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::HTTP_REQUEST), new SignalName('POST /room'),
                new HttpRequestDTO('frozen-post', HttpConstants::METHOD_POST, '/room', [], null, null, 'room update'),
            )));
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            self::assertCount(1, $sender->frames());
            self::assertFalse($roster->hasAgent(self::OTHER_TYPE));
            self::assertSame([], $master->failures);
        } finally {
            Hilos::$sr = $previousRouter;
        }
    }

    /** @return iterable<string, array{?string, ?string}> Unusable restore coordinates on a standalone node */
    public static function incompleteVisitRounds(): iterable
    {
        yield 'legacy restore' => [null, null];
        yield 'incomplete attempt' => ['abc', null];
        yield 'cluster generation' => [str_repeat('a', 32), 'generation'];
    }

    /**
     * @param ?string $attempt Attempt seen before the stop
     * @param ?string $generation Optional generation on the local row
     */
    #[DataProvider('incompleteVisitRounds')]
    public function testAnUnidentifiedRestoreClosesOnlyTheVisitReplay(?string $attempt, ?string $generation): void
    {
        $cluster = Hilos::$cluster;
        $env = Hilos::$env;
        try {
            Hilos::$cluster = new ClusterContext();
            Hilos::$env = new EnvAccessor();
            $manager = new FreezeGateTestAgentManagerDaemon();
            $server = $this->buildServer(FreezeGateTestLiftRecordingWorkerServer::class, $manager);
            $type = HilosAgentType::HILOS_ANALYTICS_VISITS;
            $manager->registerUnlinked($type, null);
            $manager->registerUnlinked(self::OTHER_TYPE, null);
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVATING, BackupAgent::AGENT_TYPE, null, $attempt, $generation);
            $server->stopAgentsForProtectedMode(BackupAgent::AGENT_TYPE, null);
            $this->passes($server, 1);
            $this->clearRoster($manager);
            $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
            $server->resumeAgentsForProtectedMode();
            $this->passes($server, 1);
            self::assertTrue($manager->wasAskedFor(self::OTHER_TYPE));
            self::assertFalse($manager->wasAskedFor($type));
            $server->ensureAgentUp($type, null);
            self::assertFalse($manager->wasAskedFor($type));
            self::assertSame(1, $server->liftHookCalls);
        } finally {
            Hilos::$cluster = $cluster;
            Hilos::$env = $env;
        }
    }

    /** @param bool $clustered Whether the standing restore has a generation */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheMasterRecoversTheVisitWaitBeforeAdoptionAndAfterLiftWithoutAnotherStop(bool $clustered): void
    {
        $this->withVisitNode($clustered, function (string $file) use ($clustered): void {
            $round = new VisitRestore(str_repeat('a', 32), $clustered ? 'f1:issuer:7' : null);
            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, BackupAgent::AGENT_TYPE, null, $round->freezeAttemptId, $round->freezeId);
            // A standing v2 descriptor written before the separate visit key existed.
            file_put_contents($file, json_encode(['version' => 2, 'row' => Hilos::$rt->hilosProtectedModeRuntime->toFreezeFileRow()],
                JSON_THROW_ON_ERROR));
            $server = $this->restartVisitNode();
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertEquals($round, $pending->getValue($server));
            self::assertSame([], $server->getProtectedModeStoppedAgents());
            $executor = new DaemonProtectedModeExecutor();
            if ($clustered) {
                $this->visitLeader($executor);
                $executor->enterInactive();
            } else {
                $mode = new StandaloneProtectedMode($executor);
                $mode->adoptStandingFreeze();
                $mode->requestDisable(new ProtectedModeDisableSignalData(BackupAgent::AGENT_TYPE, null));
            }
            $this->passes($server, 1);
            self::assertSame(1, $server->liftHookCalls);
            self::assertEquals($round, $pending->getValue($server));
            $next = $this->restartVisitNode();
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertEquals($round, $pending->getValue($next));
            self::assertNotSame($pending->getValue($server), $pending->getValue($next));
        });
    }

    /** @return iterable<string, array{bool, ?string, mixed}> Incomplete file metadata or two different observations */
    public static function unreadableVisitChecks(): iterable
    {
        $attempt = str_repeat('c', 32);
        yield 'null field' => [false, null, null];
        yield 'missing generation' => [false, null, ['freezeAttemptId' => $attempt]];
        yield 'short attempt' => [false, null, ['freezeAttemptId' => 'short', 'freezeId' => null]];
        yield 'generation on standalone' => [false, null, new VisitRestore($attempt, 'generation')->toArray()];
        yield 'no cluster generation' => [true, null, new VisitRestore($attempt, null)->toArray()];
        yield 'empty cluster generation' => [true, null, ['freezeAttemptId' => $attempt, 'freezeId' => '']];
        yield 'other occupied attempt' => [false, str_repeat('a', 32), new VisitRestore($attempt, null)->toArray()];
        yield 'other occupied generation' => [true, $attempt, new VisitRestore($attempt, 'west:07')->toArray()];
    }

    /**
     * @param bool $clustered Whether the node needs a generation
     * @param ?string $attempt Occupied restore, or null for a lifted file
     * @param mixed $extra Incomplete or inconsistent additional field
     */
    #[DataProvider('unreadableVisitChecks')]
    public function testAnUnclearVisitCheckSurvivesLiftAndClosesOnlyTheWriter(bool $clustered, ?string $attempt, mixed $extra): void
    {
        $this->withVisitNode($clustered, function (string $file) use ($clustered, $attempt, $extra): void {
            $phase = $attempt === null ? StateProtectedModeRuntime::PHASE_INACTIVE : StateProtectedModeRuntime::PHASE_ACTIVE;
            $this->freeze($phase, $attempt === null ? null : BackupAgent::AGENT_TYPE, null, $attempt, $clustered ? 'West:07' : null);
            file_put_contents($file, json_encode([
                'version' => 2, 'row' => Hilos::$rt->hilosProtectedModeRuntime->toFreezeFileRow(), 'visitRestore' => $extra,
            ], JSON_THROW_ON_ERROR));
            $server = $this->restartVisitNode();
            self::assertSame($phase, Hilos::$rt->hilosProtectedModeRuntime->phase);
            if ($attempt !== null) {
                new DaemonProtectedModeExecutor()->enterInactive();
                $server = $this->restartVisitNode();
            }
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            $manager = new ReflectionProperty(WorkerServer::class, 'agentManager')->getValue($server);
            $server->ensureAgentUp(HilosAgentType::HILOS_ANALYTICS_VISITS, null);
            self::assertFalse($manager->wasAskedFor(HilosAgentType::HILOS_ANALYTICS_VISITS));
            try {
                $server->ensureAgentUp(self::OTHER_TYPE, null);
            } catch (NoSuitableWorkerException) {
                // This master has no worker links yet. Selection follows the start gate.
            }
            self::assertTrue($manager->wasAskedFor(self::OTHER_TYPE));
        });
    }

    /** A follower can adopt the new descriptor while retaining a completed physical stop. */
    public function testAClusterImportReplacesTheVisitCheckWithoutAnotherRosterWalk(): void
    {
        $this->withVisitNode(true, function (string $file): void {
            $server = $this->restartVisitNode();
            $executor = new DaemonProtectedModeExecutor();
            $prior = new VisitRestore(str_repeat('a', 32), 'West:07');
            $next = new VisitRestore(str_repeat('b', 32), 'West:08');
            $freeze = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, 'local',
                null, $prior->freezeId, $prior->freezeAttemptId);
            $executor->enterActivating($freeze, null);
            $this->passes($server, 1);
            $executor->enterActive();
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            $old = $pending->getValue($server);
            self::assertEquals($prior, $old);
            $epoch = new ReflectionProperty(WorkerServer::class, 'protectedModeRosterEpoch');
            $before = $epoch->getValue($server);
            $target = new LocalFreezeState($freeze->withFreezeId($next->freezeId)->withFreezeAttemptId($next->freezeAttemptId),
                StateProtectedModeRuntime::ENTRY_MODE_FREEZE, StateProtectedModeRuntime::PHASE_ACTIVE);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $work = $executor->prepareFreezeWrite($view->actions->prepareFreezeImport($target));
            foreach ($work as $_) {
            }
            self::assertSame($old, $pending->getValue($server));
            self::assertTrue($work->getReturn()->isCurrent($view));
            $executor->importLocalFreeze($target, $work->getReturn());
            self::assertSame($before, $epoch->getValue($server));
            self::assertEquals($next, $pending->getValue($server));
            self::assertSame($next->toArray(), json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['visitRestore']);
            $server->settleVisitRestore(new WorkerVisitDispatch(new FreezeGateTestAgentDaemon(null), 'abcdef0123456789', 1,
                new PlacementId('local', 1, 1), $old));
            self::assertEquals($next, $pending->getValue($server));

            $current = $pending->getValue($server);
            $repeat = $executor->prepareFreezeWrite($view->actions->prepareFreezeActivation($target->descriptor, null));
            foreach ($repeat as $_) {
            }
            self::assertTrue($repeat->getReturn()->isCurrent($view));
            $executor->enterActivating($target->descriptor, null, $repeat->getReturn());
            self::assertSame($current, $pending->getValue($server));
            $this->passes($server, 1);
            $executor->enterActive();
            $executor->enterVerifying();
            $this->passes($server, 1);
            $close = $target->descriptor->withFreezeId('West:09')->withFreezeAttemptId(null);
            $work = $executor->prepareFreezeWrite($view->actions->prepareFreezeActivation($close, null));
            foreach ($work as $_) {
            }
            self::assertTrue($work->getReturn()->isCurrent($view));
            $executor->enterActivating($close, null, $work->getReturn());
            self::assertSame($current, $pending->getValue($server));
            self::assertSame('West:09', $view->freezeId);
            self::assertNull($view->freezeAttemptId);
            $restarted = $this->restartVisitNode();
            self::assertSame('West:09', Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertEquals($next, $pending->getValue($restarted));
        });
    }

    /** A new barrier alone cannot identify a restore when its initiator moved. */
    public function testAChangedInitiatorWithoutAnAttemptRequiresANewVisitCheck(): void
    {
        $this->withVisitNode(true, function (string $file): void {
            $server = $this->restartVisitNode();
            $picture = new FreezePicture(null, null);
            $first = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, 'leader',
                null, 'f1:issuer:1', str_repeat('a', 32));
            $mode = $this->stoppedVisitFollower($server, $picture, $first);
            $epoch = $server->visitClaimEpoch();
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            self::assertEquals(new VisitRestore($first->freezeAttemptId, $first->freezeId), $pending->getValue($server));

            $next = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, 'local', null, 'f1:issuer:2');
            $target = new FreezeTarget(StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
                false, ['leader', 'local'], $next);
            $picture = new FreezePicture($picture->intent->withRelease($first->freezeId, $target), null);
            $mode->onFreezeTopicChanged();
            $mode->tickSlaveSync(100);
            self::assertSame($next->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertSame($epoch + 1, $server->visitClaimEpoch());
            self::assertNull($pending->getValue($server));
            self::assertTrue(new ReflectionProperty(WorkerServer::class, 'visitRestoreRequired')->getValue($server));
            self::assertNull(json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['visitRestore']);
        });
    }

    /**
     * The follower finished its stop but missed the leader's verification window.
     *
     * @param bool $prepared Whether the follower pays for the RT draft and file in portions
     * @param bool $installed Whether the original check has settled on this master
     * @param bool $known Whether the first descriptor identifies the import
     * @param bool $anotherImport Whether the second generation names a fresh attempt
     */
    #[TestWith([false, false, true, false], 'synchronous pending')]
    #[TestWith([true, false, true, false], 'prepared pending')]
    #[TestWith([false, true, true, false], 'synchronous settled')]
    #[TestWith([true, true, true, false], 'prepared settled')]
    #[TestWith([true, false, false, false], 'unidentified predecessor')]
    #[TestWith([false, true, true, true], 'synchronous new import')]
    #[TestWith([true, true, true, true], 'prepared new import')]
    public function testFollowerRefreezeFromActiveKeepsTheOriginalVisitCheck(
        bool $prepared, bool $installed, bool $known, bool $anotherImport,
    ): void {
        $this->withVisitNode(true, function (string $file) use ($prepared, $installed, $known, $anotherImport): void {
            $server = $this->restartVisitNode();
            $sink = $this->createMock(DbSyncSink::class);
            $sink->expects(self::once())->method('catchUpProtectedModeDatabase')->willReturnCallback(static function (Closure $done): void {
                $done(new ReHydrateVerdict(null, null, true, []));
            });
            Hilos::$cluster->registerDbSyncSink($sink);
            $picture = new FreezePicture(null, null);
            $first = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, 'leader',
                null, 'f1:issuer:1', $known ? str_repeat('a', 32) : null);
            $mode = $this->stoppedVisitFollower($server, $picture, $first);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $epoch = $server->visitClaimEpoch();
            self::assertGreaterThan(0, $epoch);
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            $required = new ReflectionProperty(WorkerServer::class, 'visitRestoreRequired');
            $original = $pending->getValue($server);
            self::assertTrue($required->getValue($server));
            self::assertEquals($known ? new VisitRestore($first->freezeAttemptId, $first->freezeId) : null, $original);
            if ($installed) {
                $server->settleVisitRestore(new WorkerVisitDispatch(new FreezeGateTestAgentDaemon(null), 'abcdef0123456789', 1,
                    new PlacementId('local', 1, 1), $original));
                self::assertFalse($required->getValue($server));
            }

            $next = $first->withFreezeId('f1:issuer:2')->withFreezeAttemptId($anotherImport ? str_repeat('b', 32) : null);
            $active = StateProtectedModeRuntime::PHASE_ACTIVE;
            $target = new FreezeTarget($active, StateProtectedModeRuntime::ENTRY_MODE_FREEZE, true, ['leader', 'local'], $next);
            $picture = new FreezePicture($picture->intent->withRelease($first->freezeId, $target), null);
            $this->applyVisitDecision($mode, $prepared);
            self::assertSame([$active, $next->freezeId, $next->freezeAttemptId], [$view->phase, $view->freezeId, $view->freezeAttemptId]);
            self::assertSame($epoch, $server->visitClaimEpoch());
            $expected = $anotherImport ? new VisitRestore($next->freezeAttemptId, $next->freezeId) : $original;
            self::assertSame($expected?->toArray(), json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['visitRestore']);
            self::assertSame($anotherImport || !$installed, $required->getValue($server));
            if ($anotherImport) {
                self::assertEquals($expected, $pending->getValue($server));
            } else {
                self::assertSame($installed ? null : $original, $pending->getValue($server));
            }

            $picture = new FreezePicture($picture->intent->withRelease($next->freezeId, null), null);
            $mode->onFreezeTopicChanged();
            $mode->tickSlaveSync(100);
            $this->passes($server, 1);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view->phase);
            self::assertSame(1, $server->liftHookCalls);
            self::assertSame($anotherImport || !$installed, $required->getValue($server));
            $restarted = $this->restartVisitNode();
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertTrue($required->getValue($restarted));
            self::assertEquals($expected, $pending->getValue($restarted));
        });
    }

    /**
     * @param bool $prepared Whether the follower prepares the file in portions
     * @param bool $opened Whether the follower resumed its roster in the first window
     * @param bool $missed Whether another restore ran before the operator closed the window
     */
    #[TestWith([false, false, true], 'stopped, missed import')]
    #[TestWith([true, false, true], 'stopped, missed import, prepared')]
    #[TestWith([false, true, true], 'old window, missed import')]
    #[TestWith([true, true, true], 'old window, missed import, prepared')]
    #[TestWith([false, true, false], 'observed window, immediate close')]
    #[TestWith([true, true, false], 'observed window, immediate close, prepared')]
    public function testFollowerKeepsTheVisitCheckOnlyForTheWindowBeingClosed(bool $prepared, bool $opened, bool $missed): void
    {
        $this->withVisitNode(true, function (string $file) use ($prepared, $opened, $missed): void {
            $server = $this->restartVisitNode();
            $sink = $this->createMock(DbSyncSink::class);
            $sink->expects(self::exactly($opened ? 2 : 1))->method('catchUpProtectedModeDatabase')
                ->willReturnCallback(static function (Closure $done): void {
                    $done(new ReHydrateVerdict(null, null, true, []));
                });
            Hilos::$cluster->registerDbSyncSink($sink);
            $picture = new FreezePicture(null, null);
            $first = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, 'leader',
                null, 'f1:issuer:1', str_repeat('a', 32));
            $mode = $this->stoppedVisitFollower($server, $picture, $first);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $full = StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
            $window = StateProtectedModeRuntime::PHASE_VERIFYING;
            $active = StateProtectedModeRuntime::PHASE_ACTIVE;
            $firstWindow = new FreezeTarget($window, $full, true, ['leader', 'local'], $first, new FreezeWindow([], [], null));
            $leader = new FreezeIntent(1, $firstWindow, []);
            if ($opened) {
                $picture = new FreezePicture($leader, null);
                $this->applyVisitDecision($mode, false);
                $this->passes($server, 1);
                $mode->tickSlaveSync(100);
                self::assertSame([$window, $first->freezeId, 1], [$view->phase, $view->freezeId, $server->liftHookCalls]);
            }
            $epoch = $server->visitClaimEpoch();
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            $required = new ReflectionProperty(WorkerServer::class, 'visitRestoreRequired');
            $original = $pending->getValue($server);
            self::assertEquals(new VisitRestore($first->freezeAttemptId, $first->freezeId), $original);
            if ($opened) {
                $server->settleVisitRestore(new WorkerVisitDispatch(new FreezeGateTestAgentDaemon(null), 'abcdef0123456789', 1,
                    new PlacementId('local', 1, 1), $original));
            }
            self::assertSame(!$opened, $required->getValue($server));

            // Only the leader sees the intermediate import. The follower receives the final snapshot.
            if ($missed) {
                $second = $first->withFreezeId('f1:issuer:2')->withFreezeAttemptId(str_repeat('b', 32));
                $leader = $leader->withRelease($first->freezeId,
                    new FreezeTarget($window, $full, true, ['leader'], $second, new FreezeWindow([], [], null)));
            }
            $previous = $leader->target->descriptor;
            $close = $previous->withFreezeId($missed ? 'f1:issuer:3' : 'f1:issuer:2')->withFreezeAttemptId(null);
            $picture = new FreezePicture($leader->withRelease($previous->freezeId, new FreezeTarget($active, $full, true, ['leader'], $close)), null);
            self::assertTrue($picture->intent->allowsRelease($first->freezeId));
            $this->applyVisitDecision($mode, $prepared);
            self::assertSame($epoch + (int) $opened, $server->visitClaimEpoch());
            if ($opened) {
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
                $this->passes($server, 1);
                $mode->tickSlaveSync(100);
            }
            self::assertSame([$active, $close->freezeId, null], [$view->phase, $view->freezeId, $view->freezeAttemptId]);
            $occupied = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('visitRestore', $occupied);
            $afterClose = [$occupied['visitRestore'], $required->getValue($server), $pending->getValue($server)];

            $picture = new FreezePicture($picture->intent->withRelease($close->freezeId, null), null);
            $this->applyVisitDecision($mode, false);
            $this->passes($server, 1);
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view->phase);
            self::assertSame($opened ? 2 : 1, $server->liftHookCalls);
            $lifted = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('visitRestore', $lifted);
            $afterLift = [$lifted['visitRestore'], $required->getValue($server), $pending->getValue($server)];
            $restarted = $this->restartVisitNode();
            self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
            self::assertTrue($required->getValue($restarted));
            $expected = $missed ? null : $original;
            $check = [$expected?->toArray(), $missed, null];
            self::assertSame([$check, $check], [$afterClose, $afterLift]);
            self::assertEquals($expected, $pending->getValue($restarted));
        });
    }

    /**
     * @param bool $prepared Whether the close prepares the RT write and file in portions
     * @param bool $confirm Whether the restarted node receives the open window before the close
     * @param bool $settle Whether the writer settles the check in that window
     * @param bool $restart Whether the node restarts again before the close
     * @param bool $complete Whether the local reread confirms the restored window
     */
    #[TestWith([false, true, false, false, true], 'confirmed, pending')]
    #[TestWith([true, true, true, false, true], 'confirmed, settled, prepared')]
    #[TestWith([false, false, false, false, true], 'cold')]
    #[TestWith([true, false, false, false, true], 'cold, prepared')]
    #[TestWith([true, true, false, true, true], 'another restart after confirmation')]
    #[TestWith([true, true, false, false, false], 'reread incomplete')]
    public function testRestoreWindowConfirmationAfterRestart(
        bool $prepared, bool $confirm, bool $settle, bool $restart, bool $complete,
    ): void {
        $this->withVisitNode(true, function (string $file) use ($prepared, $confirm, $settle, $restart, $complete): void {
            [, , , $window] = $this->visitPredecessor(true, lift: false);
            $server = $this->restartVisitNode();
            [$mode, $mesh, $held] = $this->visitReplica((int) $confirm + (int) !$restart, $complete);
            $first = $window->target->descriptor;
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            self::assertSame([StateProtectedModeRuntime::PHASE_VERIFYING, $first->freezeId, $first->freezeAttemptId],
                [$view->phase, $view->freezeId, $view->freezeAttemptId]);
            if ($confirm) {
                $basis = $view->getState()->draftBasisGuard();
                $inode = fileinode($file);
                $mesh->receive($held, $window);
                $mode->onFreezeIntentAccepted($held, $window);
                $this->applyVisitDecision($mode, $prepared);
                self::assertEquals($complete ? new FreezeApplied($first->freezeId, $view->phase, false) : null, $mesh->applied);
                self::assertTrue($basis());
                clearstatcache(true, $file);
                self::assertSame($inode, fileinode($file));
                self::assertSame(0, $server->visitClaimEpoch());
            }
            if ($restart) {
                $server = $this->restartVisitNode();
                [$mode, $mesh, $held] = $this->visitReplica(1);
            }
            $close = $window->withRelease($first->freezeId, $this->closedVisitTarget($first));
            $mesh->receive($held, $close);
            $mode->onFreezeIntentAccepted($held, $close);
            $this->checkVisitClose($file, $server, $mode, $mesh, $close, $prepared, true, $confirm && $complete && !$restart, $settle);
        });
    }

    /**
     * @param bool $prepared Whether to prepare the inherited decision in portions
     * @param bool $opened Whether this node opened the previous window and returned its roster
     * @param string $release Which publication carries the release of the predecessor
     * @param int $term Original term of the closed target
     */
    #[TestWith([false, false, 'target', 1], 'stopped')]
    #[TestWith([true, false, 'target', 1], 'stopped, prepared')]
    #[TestWith([false, true, 'target', 1], 'open window')]
    #[TestWith([true, true, 'target', 1], 'open window, prepared')]
    #[TestWith([true, false, 'target', 3], 'different term')]
    #[TestWith([true, false, 'earlier', 1], 'release only in earlier history')]
    #[TestWith([true, false, 'later', 1], 'release only in later history')]
    public function testRestoreCloseAcceptedBeforePromotion(bool $prepared, bool $opened, string $release, int $term): void
    {
        $this->withVisitNode(true, function (string $file) use ($prepared, $opened, $release, $term): void {
            [$server, $mode, $mesh, $prior] = $this->visitPredecessor($opened);
            $relay = new FakeClusterInitiatorRelay();
            Hilos::$cluster->registerProtectedModeInitiatorRelay($relay);
            $first = $prior->target->descriptor;
            if ($release === 'earlier') {
                $held = $mesh->freezeSession('leader');
                $history = $prior->withRelease($first->freezeId, null);
                $mesh->receive($held, $history);
                $mode->onFreezeIntentAccepted($held, $history);
            }
            $mesh->disconnect($mesh->freezeSession('leader'));
            $mode->onFreezeAuthorityLost();
            $held = $mesh->connect('leader', NodeRole::Master);
            $mesh->term = $term;
            $target = $this->closedVisitTarget($first);
            $close = new FreezeIntent($term, $target, $release === 'target' ? ['issuer' => 1] : []);
            $mesh->receive($held, $close);
            $mode->onFreezeIntentAccepted($held, $close);
            if ($release === 'later') {
                // A later leader knows the release, but has no target of its own.
                $history = new FreezeIntent(++$mesh->term, null, ['issuer' => 1]);
                $mesh->receive($held, $history);
                $mode->onFreezeIntentAccepted($held, $history);
            }
            self::assertSame($first->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertSame($first->freezeId, $mesh->applied->freezeId);
            $this->electVisitReplica($mode, $mesh);
            $this->checkVisitClose($file, $server, $mode, $mesh, $close, $prepared, $opened, $release === 'target' && $term === 1, $opened);
            self::assertSame([], $relay->readyCalls);
        });
    }

    /** @param string $change Which input changes before the draft can be installed */
    #[TestWith(['row'], 'new row sharing the generation')]
    #[TestWith(['attempt'], 'different attempt on the same row')]
    #[TestWith(['check'], 'file check no longer identifies the attempt')]
    #[TestWith(['decision'], 'new decision before application')]
    public function testPreparedRestoreCloseLosesItsBasisBetweenPortions(string $change): void
    {
        $this->withVisitNode(true, function (string $file) use ($change): void {
            [$server, $mode, $mesh, $prior] = $this->visitPredecessor(false, lift: false);
            $epoch = $server->visitClaimEpoch();
            $first = $prior->target->descriptor;
            $held = $mesh->freezeSession('leader');
            $target = $this->closedVisitTarget($first);
            $close = $prior->withRelease($first->freezeId, $target);
            $mesh->receive($held, $close);
            $mode->onFreezeIntentAccepted($held, $close);
            $this->electVisitReplica($mode, $mesh);

            $loop = new EventLoop();
            $mode->attachSlaveSyncEventLoop($loop);
            try {
                // Pay one step at a time so the last encoding step leaves publication for the next turn.
                $work = new ReflectionProperty(ClusterProtectedMode::class, 'slaveSyncLocalWork');
                $draft = null;
                for ($step = 0; $step < 192 * FreezeDispatchBudget::STEPS && $mode->hasSlaveSyncReadyWork(includeQueued: true); ++$step) {
                    $loop->tick();
                    $mode->dispatchSlaveSyncReady(100, new RtWorkBudget(1, FreezeDispatchBudget::BYTES));
                    $draft = $work->getValue($mode)?->phaseDraft;
                    if ($draft !== null && !$draft->valid()) {
                        break;
                    }
                }
                self::assertNotNull($draft);
                self::assertFalse($draft->valid());
                self::assertTrue($draft->getReturn()->isCurrent(Hilos::$rt->hilosProtectedModeRuntime));
                self::assertSame($server->protectedModeFreezeStore()->visitRestore, $draft->getReturn()->next);
            } finally {
                $mode->detachSlaveSyncEventLoop();
                $loop->close();
            }
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            self::assertSame($first->freezeId, $view->freezeId);
            self::assertNull($mesh->intent);
            if ($change === 'row') {
                $basis = $view->freezeGenerationBasis();
                Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, $view->getState()->draftRow());
                $mounted = Hilos::$rt->hilosProtectedModeRuntime->freezeGenerationBasis();
                self::assertNotSame($basis[0], $mounted[0]);
                self::assertSame($basis[1], $mounted[1]);
            } elseif ($change === 'attempt') {
                $basis = $view->freezeGenerationBasis();
                $view->actions->importLocalFreeze(new LocalFreezeState($first->withFreezeAttemptId(null), $view->entryMode, $view->phase));
                self::assertSame($basis, $view->freezeGenerationBasis());
                self::assertNull($view->freezeAttemptId);
            } elseif ($change === 'check') {
                $unknown = new VisitRestoreMark(null);
                $server->protectedModeFreezeStore()->recordVisitRestore($unknown);
                $server->expectVisitRestore($unknown);
            } else {
                $mode->onLostLeadership();
                $mesh->leader = 'leader';
                $held = $mesh->connect('leader', NodeRole::Master);
                $replacement = new FreezeIntent(++$mesh->term, $target, $close->releases);
                $mesh->receive($held, $replacement);
                $mode->onFreezeIntentAccepted($held, $replacement);
                $this->electVisitReplica($mode, $mesh);
            }
            $this->applyVisitDecision($mode, true);
            self::assertSame($mesh->term, $mesh->intent->term);
            self::assertSame($target->descriptor->freezeId, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertSame($epoch, $server->visitClaimEpoch());
            self::assertTrue(new ReflectionProperty(WorkerServer::class, 'visitRestoreRequired')->getValue($server));
            self::assertNull(new ReflectionProperty(WorkerServer::class, 'visitRestore')->getValue($server));
            self::assertNull(json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['visitRestore']);
        });
    }

    /** @param bool $enable Whether the new leader starts another import in the inherited window */
    #[TestWith([false], 'operator close')]
    #[TestWith([true], 'new import')]
    public function testRestoreWindowInheritedByItsNewLeader(bool $enable): void
    {
        $this->withVisitNode(true, function (string $file) use ($enable): void {
            [$server, $mode, $mesh, $window] = $this->visitPredecessor(true, lift: false);
            $original = $server->protectedModeFreezeStore()->visitRestore->round;
            $this->electVisitReplica($mode, $mesh);
            $this->applyVisitDecision($mode, true);
            self::assertSame(2, $mesh->intent->term);
            self::assertSame($window->target->descriptor, $mesh->intent->target->descriptor);
            self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $mesh->intent->target->phase);
            $epoch = $server->visitClaimEpoch();
            if ($enable) {
                $mode->onEnable('local', new ProtectedModeEnableSignalData(
                    BackupAgent::RESTORE_OPERATION, null, null, BackupAgent::AGENT_TYPE, null, 'local', freezeAttemptId: str_repeat('b', 32),
                ));
            } else {
                $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(BackupAgent::AGENT_TYPE, null, $original->freezeId));
            }
            $this->applyVisitDecision($mode, true);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
            self::assertSame($epoch + 1, $server->visitClaimEpoch());
            self::assertTrue($mesh->intent->allowsRelease($original->freezeId));
            self::assertNotSame($original->freezeId, $view->freezeId);
            self::assertSame($enable ? str_repeat('b', 32) : null, $view->freezeAttemptId);
            $expected = $enable ? new VisitRestore(str_repeat('b', 32), $view->freezeId) : $original;
            self::assertEquals($expected, new ReflectionProperty(WorkerServer::class, 'visitRestore')->getValue($server));
            self::assertSame($expected->toArray(), json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['visitRestore']);
        });
    }

    /**
     * @param string $generation Replacement barrier with no new attempt
     * @param bool $released Whether the decision explicitly releases the original barrier
     * @param int $term Authority publishing the replacement
     */
    #[TestWith(['f1:other:2', true, 1], 'unrelated issuer')]
    #[TestWith(['legacy', true, 1], 'opaque successor')]
    #[TestWith(['f1:issuer:2', false, 1], 'ordinal alone')]
    #[TestWith(['f1:issuer:2', true, 3], 'issuer returned after another term')]
    public function testAmbiguousRefreezeRetainsTheStopWithoutNamingTheImport(string $generation, bool $released, int $term): void
    {
        $this->withVisitNode(true, function (string $file) use ($generation, $released, $term): void {
            $server = $this->restartVisitNode();
            $picture = new FreezePicture(null, null);
            $first = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, 'leader',
                null, 'f1:issuer:1', str_repeat('a', 32));
            $mode = $this->stoppedVisitFollower($server, $picture, $first);
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            self::assertEquals(new VisitRestore($first->freezeAttemptId, $first->freezeId), $pending->getValue($server));
            $epoch = $server->visitClaimEpoch();
            $target = new FreezeTarget(StateProtectedModeRuntime::PHASE_ACTIVE, StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
                true, ['leader'], $first->withFreezeId($generation)->withFreezeAttemptId(null));
            $intent = new FreezeIntent($term, $target, []);
            $picture = new FreezePicture($released ? $intent->withRelease($first->freezeId, $target) : $intent, null);
            $this->applyVisitDecision($mode, true);
            self::assertSame($generation, Hilos::$rt->hilosProtectedModeRuntime->freezeId);
            self::assertSame($epoch, $server->visitClaimEpoch());
            self::assertTrue(new ReflectionProperty(WorkerServer::class, 'visitRestoreRequired')->getValue($server));
            self::assertNull($pending->getValue($server));
            self::assertNull(json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['visitRestore']);
        });
    }

    /**
     * @param bool $clustered Whether closing the verification window replaces the barrier generation
     * @param bool $installed Whether the first visit writer already installed
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testClosingTheWindowPreservesTheExistingVisitCheck(bool $clustered, bool $installed): void
    {
        $this->withVisitNode($clustered, function (string $file) use ($clustered, $installed): void {
            $server = $this->restartVisitNode();
            $executor = new DaemonProtectedModeExecutor();
            $round = new VisitRestore(str_repeat('b', 32), $clustered ? 'f1:issuer:8' : null);
            $freeze = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null,
                $clustered ? 'local' : null, null, $round->freezeId, $round->freezeAttemptId);
            $executor->enterActivating($freeze, null);
            $this->passes($server, 1);
            $executor->enterActive();
            $executor->enterVerifying();
            $this->passes($server, 1);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
            $required = new ReflectionProperty(WorkerServer::class, 'visitRestoreRequired');
            $original = $pending->getValue($server);
            self::assertEquals($round, $original);
            if ($installed) {
                $server->settleVisitRestore(new WorkerVisitDispatch(new FreezeGateTestAgentDaemon(null), 'abcdef0123456789', 1,
                    $clustered ? new PlacementId('local', 1, 1) : null, $original));
            }
            if ($clustered) {
                $mode = $this->visitLeader($executor);
                new ReflectionMethod(ClusterProtectedMode::class, 'refreeze')->invoke($mode, static fn (): bool => true);
                self::assertNotSame($round->freezeId, $view->freezeId);
            } else {
                $mode = new StandaloneProtectedMode($executor);
                $mode->adoptStandingFreeze();
                $mode->requestRefreeze(new ProtectedModeRefreezeSignalData(BackupAgent::AGENT_TYPE, null));
            }
            self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
            self::assertNull($view->freezeAttemptId);
            self::assertSame(!$installed, $required->getValue($server));
            self::assertSame($installed ? null : $original, $pending->getValue($server));
            $this->passes($server, 1);
            $executor->enterActive();
            $executor->enterInactive();
            self::assertSame($round->toArray(), json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['visitRestore']);
            self::assertSame(!$installed, $required->getValue($server));
            $executor->enterActivating($freeze->withFreezeAttemptId(str_repeat('c', 32))->withFreezeId($clustered ? 'f1:issuer:9' : null), null);
            self::assertSame(str_repeat('c', 32), $pending->getValue($server)->freezeAttemptId);
        });
    }

    public function testResumeBringsTheStoppedRosterBackAndFiresTheLiftHook(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestLiftRecordingWorkerServer::class, $manager);
        $manager->registerUnlinked(self::OTHER_TYPE, null);

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
        $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, null);
        $this->passes($server, 1);
        $this->clearRoster($manager);

        // The executor writes the inactive phase before it resumes, so the replayed starts
        // pass the gate on their own.
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $server->resumeAgentsForProtectedMode();
        $this->passes($server, 1);

        $this->assertTrue($manager->wasAskedFor(self::OTHER_TYPE), 'The remembered agent must come back on lift.');
        $this->assertSame(1, $server->liftHookCalls, 'The lift hook must fire once, after the roster is replayed.');
    }

    /**
     * An agent the freeze stopped awaits the lift until the walk asks for it back.
     *
     * True once the stop has remembered it, and still true while it sits in the replay queue
     * before its turn. False for the initiator, who was never stopped, and false once the walk
     * has asked for the agent (HIL-1208).
     */
    public function testAnAgentTheFreezeStoppedAwaitsTheLiftUntilTheWalkAsksForIt(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $manager->registerUnlinked(self::OTHER_TYPE, null);

        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
        $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, null);
        $this->passes($server, 1);

        $this->assertTrue($server->awaitsProtectedModeResume(self::OTHER_TYPE, null));
        $this->assertFalse($server->awaitsProtectedModeResume(self::INITIATOR_TYPE, null));

        $this->clearRoster($manager);
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $server->resumeAgentsForProtectedMode();

        $this->assertTrue(
            $server->awaitsProtectedModeResume(self::OTHER_TYPE, null),
            'The agent still awaits the lift while it sits in the replay queue.',
        );

        $this->passes($server, 1);

        $this->assertFalse($server->awaitsProtectedModeResume(self::OTHER_TYPE, null));
    }

    public function testStoppingForTheFreezeSkipsAnIndexedInitiator(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestLiftRecordingWorkerServer::class, $manager);
        $manager->registerUnlinked(self::OTHER_TYPE, null);
        $manager->registerUnlinked(self::INITIATOR_TYPE, '3');

        // A non-null initiator index used to hit a TypeError under strict_types: the port
        // declared ?string where buildAgentId() takes string.
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, 3);
        $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, '3');
        $this->passes($server, 2);
        $this->clearRoster($manager);

        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $server->resumeAgentsForProtectedMode();
        $this->passes($server, 2);

        $this->assertTrue($manager->wasAskedFor(self::OTHER_TYPE), 'Every agent but the initiator is stopped and replayed.');
        $this->assertFalse(
            $manager->wasAskedFor(self::INITIATOR_TYPE . ':3'),
            'The initiator kept running through the freeze, so it is in no remembered roster.',
        );
    }

    public function testTheDefaultLiftHookStartsThePerNodeAgents(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $this->bindAppClass(FreezeGateTestHilos::class);
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);

        // The roster is captured once on entry, so an agent the gate refused mid-freeze is in
        // no list; the per-node registry is what the framework can bring back on its own.
        $server->liftPublic();

        $this->assertTrue($manager->wasAskedFor(self::PER_NODE_TYPE));
    }

    /**
     * The count is the agents still held. The stop queue is not in it, the move into the resume
     * queue does not drop it, and a start the walk has asked for leaves it.
     */
    public function testTheHeldCountFollowsTheStopAndTheResumeQueue(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $manager->registerUnlinked(self::OTHER_TYPE, null);
        $manager->registerUnlinked(self::PER_NODE_TYPE, null);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);

        $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, null);

        $this->assertSame(0, $this->heldCount($server), 'Agents still waiting to be stopped are not held yet.');

        $this->passes($server, 1);
        $this->assertSame(2, $this->heldCount($server));

        $server->resumeAgentsForProtectedMode();
        $this->assertSame(2, $this->heldCount($server), 'Moving the held set into the resume queue keeps the count.');

        $this->passes($server, 1);
        $this->assertSame(0, $this->heldCount($server), 'A start the walk has asked for has left the hold.');
    }

    /**
     * One agent remembered in both lists is one hold. The count is the union, not the sum.
     */
    public function testAnAgentListedInBothHoldListsIsCountedOnce(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $manager->registerUnlinked(self::OTHER_TYPE, null);
        $manager->registerUnlinked(self::PER_NODE_TYPE, null);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
        $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, null);
        $this->passes($server, 2);

        $stopped = new ReflectionProperty(WorkerServer::class, 'protectedModeStoppedAgents')->getValue($server);
        $this->assertIsArray($stopped);
        $this->assertCount(2, $stopped);
        new ReflectionProperty(WorkerServer::class, 'protectedModeResumeQueue')->setValue($server, [$stopped[0]]);

        $this->assertSame(2, $this->heldCount($server));
    }

    /**
     * The published exception list is the agents both gates already let through.
     *
     * Mail and Status stay running and may start, and both appear in the list. The initiator is named on the row, not in the list.
     */
    public function testThePreservedListIsWhatBothGatesAlreadyLetThrough(): void
    {
        $manager = new FreezeGateTestAgentManagerDaemon();
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
        $manager->registerUnlinked(self::OTHER_TYPE, null);
        $manager->registerUnlinked(HilosAgentType::HILOS_MAIL, null);
        $manager->registerUnlinked(HilosAgentType::HILOS_STATUS, null);
        $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);

        $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, null);
        $this->passes($server, 2);

        $diagnostics = $server->getProtectedModeAgentDiagnostics();
        $this->assertSame(
            [HilosAgentType::HILOS_MAIL, HilosAgentType::HILOS_STATUS],
            $diagnostics[StateProtectedModeRuntime::preservedAgentTypes],
        );
        $this->assertContains(
            HilosAgentType::HILOS_STATUS,
            $diagnostics[StateProtectedModeRuntime::preservedAgentTypes],
        );
        $this->assertNotContains(
            self::INITIATOR_TYPE,
            $diagnostics[StateProtectedModeRuntime::preservedAgentTypes],
        );
        $this->assertSame(1, $diagnostics[StateProtectedModeRuntime::stoppedAgentCount]);
        $this->assertTrue($diagnostics[StateProtectedModeRuntime::agentStartGateClosed]);
        $this->assertNotContains(HilosAgentType::HILOS_MAIL, $server->getProtectedModeStoppedAgents());
        $this->assertNotContains(HilosAgentType::HILOS_STATUS, $server->getProtectedModeStoppedAgents());

        $manager->askedFor = [];
        $mailReachedSelection = false;
        try {
            $server->startAgentPublic(HilosAgentType::HILOS_MAIL);
        } catch (NoSuitableWorkerException) {
            $mailReachedSelection = true;
        }
        $this->assertTrue($mailReachedSelection, 'The start gate lets the preserved mail pool through.');

        $manager->askedFor = [];
        $statusReachedSelection = false;
        try {
            $server->startAgentPublic(HilosAgentType::HILOS_STATUS);
        } catch (NoSuitableWorkerException) {
            $statusReachedSelection = true;
        }
        $this->assertTrue($statusReachedSelection, 'The public Status publisher passes the same start gate.');
    }

    public function testPreservedTypesAndWaitingWorkersSurviveEveryOccupiedPhase(): void
    {
        foreach ([
            StateProtectedModeRuntime::PHASE_ACTIVATING, StateProtectedModeRuntime::PHASE_ACTIVE,
            StateProtectedModeRuntime::PHASE_VERIFYING, StateProtectedModeRuntime::PHASE_DEACTIVATING,
        ] as $phase) {
            $manager = new FreezeGateTestAgentManagerDaemon();
            $server = $this->buildServer(FreezeGateTestWorkerServer::class, $manager);
            $this->freeze($phase, self::INITIATOR_TYPE, null);
            $waiting = [];
            foreach ([self::INITIATOR_TYPE, HilosAgentType::HILOS_MAIL, HilosAgentType::HILOS_STATUS, self::OTHER_TYPE] as $type) {
                $manager->registerUnlinked($type, null);
                $waiting[$type] = new AwaitingWorkerAgent($type, $type, null, false, hrtime(true) / 1e9 + 10, false);
            }
            new ReflectionProperty(WorkerServer::class, 'agentsAwaitingWorker')->setValue($server, $waiting);
            new ReflectionProperty(WorkerServer::class, 'workerWaitCounts')->setValue($server, [
                WorkerConstants::TYPE_REGULAR => 4,
                WorkerConstants::TYPE_MONOPOLISTIC => 0,
            ]);
            $server->stopAgentsForProtectedMode(self::INITIATOR_TYPE, null);
            $this->passes($server, 4);
            self::assertSame([
                self::INITIATOR_TYPE, HilosAgentType::HILOS_MAIL, HilosAgentType::HILOS_STATUS,
            ], array_keys(new ReflectionProperty(WorkerServer::class, 'agentsAwaitingWorker')->getValue($server)), $phase);
            self::assertNotContains(HilosAgentType::HILOS_STATUS, $server->getProtectedModeStoppedAgents(), $phase);
            self::assertNotContains(HilosAgentType::HILOS_MAIL, $server->getProtectedModeStoppedAgents(), $phase);
            foreach ([HilosAgentType::HILOS_MAIL, HilosAgentType::HILOS_STATUS, self::INITIATOR_TYPE, self::OTHER_TYPE] as $type) {
                $refused = new ReflectionClass(WorkerServer::class)->getMethod('protectedModeRefusesStart')->invoke($server, $type, null);
                self::assertSame($type === self::OTHER_TYPE && $phase !== StateProtectedModeRuntime::PHASE_VERIFYING, $refused, $phase);
            }
        }
    }

    /**
     * Publishing writes this node's id and an honest zero, then leaves an unchanged tuple alone.
     *
     * The open gate of the verification window is false, not null. Active is closed.
     */
    public function testPublishNamesThisNodeAndSkipsAnUnchangedTuple(): void
    {
        $cluster = Hilos::$cluster;
        $router = Hilos::$sr;
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        try {
            Hilos::$cluster = null;
            Hilos::$sr = null;
            $server = $this->buildServer(FreezeGateTestWorkerServer::class, new FreezeGateTestAgentManagerDaemon());
            $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);

            $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->diagnosticsNodeId);
            $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->stoppedAgentCount);
            $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->preservedAgentTypes);
            $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->agentStartGateClosed);

            $server->publishDiagnosticsPublic();

            $this->assertSame(
                StateHilosClusterNode::STANDALONE_NODE_ID,
                Hilos::$rt->hilosProtectedModeRuntime->diagnosticsNodeId,
            );
            $this->assertSame(0, Hilos::$rt->hilosProtectedModeRuntime->stoppedAgentCount);
            $this->assertSame(
                [HilosAgentType::HILOS_MAIL, HilosAgentType::HILOS_STATUS],
                Hilos::$rt->hilosProtectedModeRuntime->preservedAgentTypes,
            );
            $this->assertSame(false, Hilos::$rt->hilosProtectedModeRuntime->agentStartGateClosed);

            $state = Hilos::$rt->hilosProtectedModeRuntime->getState();
            $this->assertInstanceOf(StateProtectedModeRuntime::class, $state);
            $baseline = new ReflectionProperty(RtState::class, 'rtSyncBaseline');
            $stored = $baseline->getValue($state);
            $this->assertInstanceOf(RtRowDescriptor::class, $stored);
            $fields = $stored->fields;
            $fields[StateProtectedModeRuntime::stoppedAgentCount] = 99;
            $baseline->setValue($state, new RtRowDescriptor($fields, $stored->defaults));

            $server->publishDiagnosticsPublic();

            $after = $baseline->getValue($state);
            $this->assertInstanceOf(RtRowDescriptor::class, $after);
            $this->assertSame(99, $after->fields[StateProtectedModeRuntime::stoppedAgentCount]);
            $this->assertSame(0, Hilos::$rt->hilosProtectedModeRuntime->stoppedAgentCount);

            $this->freeze(StateProtectedModeRuntime::PHASE_VERIFYING, self::INITIATOR_TYPE, null);
            $server->publishDiagnosticsPublic();
            $this->assertSame(false, Hilos::$rt->hilosProtectedModeRuntime->agentStartGateClosed);
            $this->assertSame(
                StateHilosClusterNode::STANDALONE_NODE_ID,
                Hilos::$rt->hilosProtectedModeRuntime->diagnosticsNodeId,
            );

            $this->freeze(StateProtectedModeRuntime::PHASE_ACTIVE, self::INITIATOR_TYPE, null);
            $server->publishDiagnosticsPublic();
            $this->assertSame(true, Hilos::$rt->hilosProtectedModeRuntime->agentStartGateClosed);
        } finally {
            Hilos::$cluster = $cluster;
            Hilos::$sr = $router;
            RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        }
    }

    public function testPublishLeavesTheRowAloneWhileItIsUnmounted(): void
    {
        $server = $this->buildServer(FreezeGateTestWorkerServer::class, new FreezeGateTestAgentManagerDaemon());

        Hilos::$rt = null;
        $server->publishDiagnosticsPublic();
        $this->assertNull(Hilos::$rt);

        Hilos::$rt = new FreezeGateTestRtContext();
        $server->publishDiagnosticsPublic();
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime);
    }

    /**
     * @param FreezeGateTestLiftRecordingWorkerServer Local master that completes the physical stop
     * @param FreezePicture $picture Latest accepted decision on the leader link
     * @param ProtectedModeQuiesceData $first Original restore descriptor
     * @return ClusterProtectedMode Follower that has applied the first closed barrier
     */
    private function stoppedVisitFollower(
        FreezeGateTestLiftRecordingWorkerServer $server, FreezePicture &$picture, ProtectedModeQuiesceData $first,
    ): ClusterProtectedMode {
        $mode = new ClusterProtectedMode('local', $this->followerMesh($picture), new DaemonProtectedModeExecutor());
        Hilos::$cluster->registerProtectedMode($mode);
        $full = StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $active = StateProtectedModeRuntime::PHASE_ACTIVE;
        $nodes = ['leader', 'local'];
        $opening = new FreezeTarget(StateProtectedModeRuntime::PHASE_ACTIVATING, $full, false, $nodes, $first);
        $picture = new FreezePicture(new FreezeIntent(1, $opening, []), null);
        $mode->onFreezeTopicChanged();
        $mode->tickSlaveSync(100);
        $this->passes($server, 1);
        $mode->tickSlaveSync(100);
        $picture = new FreezePicture(new FreezeIntent(1, new FreezeTarget($active, $full, true, $nodes, $first), []), null);
        $mode->onFreezeTopicChanged();
        $mode->tickSlaveSync(100);
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        self::assertSame([$active, $first->freezeId, $first->freezeAttemptId], [$view->phase, $view->freezeId, $view->freezeAttemptId]);
        return $mode;
    }

    /**
     * @param int $reads Local database barriers expected on this master
     * @param bool $complete Whether the first reread succeeds
     * @return array{ClusterProtectedMode, FakeProtectedModeMesh, PeerNodeSession} Coordinator and exact leader link
     */
    private function visitReplica(int $reads, bool $complete = true): array
    {
        $sink = $this->createMock(DbSyncSink::class);
        $sink->expects(self::exactly($reads))->method('catchUpProtectedModeDatabase')
            ->willReturnCallback(static function (Closure $done) use (&$complete): void {
                $done(new ReHydrateVerdict(null, null, $complete, []));
                $complete = true;
            });
        Hilos::$cluster->registerDbSyncSink($sink);
        $mesh = new FakeProtectedModeMesh(new PeerServer('127.0.0.1', 0, NodeIdentity::of('local', 'Local', NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared()));
        $mesh->leader = 'leader';
        $mode = new ClusterProtectedMode('local', $mesh, new DaemonProtectedModeExecutor());
        $mesh->windowChanged = static fn () => $mode->onFreezeTopicChanged(windowChanged: true);
        Hilos::$cluster->registerProtectedMode($mode);
        return [$mode, $mesh, $mesh->connect('leader', NodeRole::Master)];
    }

    /**
     * @param bool $opened Whether to return the stopped roster in the first window
     * @param bool $lift Whether this master will also apply the final release
     * @return array{FreezeGateTestLiftRecordingWorkerServer, ClusterProtectedMode, FakeProtectedModeMesh, FreezeIntent} Applied predecessor
     */
    private function visitPredecessor(bool $opened, bool $lift = true): array
    {
        $server = $this->restartVisitNode();
        [$mode, $mesh, $held] = $this->visitReplica((int) $opened + (int) $lift);
        $first = new ProtectedModeQuiesceData(BackupAgent::RESTORE_OPERATION, BackupAgent::AGENT_TYPE, null, 'leader',
            null, 'f1:issuer:1', str_repeat('a', 32));
        $full = StateProtectedModeRuntime::ENTRY_MODE_FREEZE;
        $active = StateProtectedModeRuntime::PHASE_ACTIVE;
        $prior = new FreezeIntent(1, new FreezeTarget($active, $full, true, ['leader'], $first), ['earlier' => 1]);
        $mesh->receive($held, $prior);
        $this->applyVisitDecision($mode, false);
        $this->passes($server, 1);
        $mode->tickSlaveSync(100);
        self::assertEquals(new FreezeApplied($first->freezeId, $active, true), $mesh->applied);
        if ($opened) {
            $window = StateProtectedModeRuntime::PHASE_VERIFYING;
            $target = new FreezeTarget($window, $full, true, ['leader'], $first, new FreezeWindow([], [], null));
            $prior = new FreezeIntent(1, $target, $prior->releases);
            $mesh->receive($held, $prior);
            $this->applyVisitDecision($mode, false);
            $this->passes($server, 1);
            $mode->tickSlaveSync(100);
            self::assertEquals(new FreezeApplied($first->freezeId, $window, false), $mesh->applied);
            self::assertSame(1, $server->liftHookCalls);
        }
        self::assertEquals(new VisitRestore($first->freezeAttemptId, $first->freezeId), $server->protectedModeFreezeStore()->visitRestore->round);
        return [$server, $mode, $mesh, $prior];
    }

    /**
     * @param ProtectedModeQuiesceData $first Original restore
     * @return FreezeTarget Immediate close without another import
     */
    private function closedVisitTarget(ProtectedModeQuiesceData $first): FreezeTarget
    {
        return new FreezeTarget(StateProtectedModeRuntime::PHASE_ACTIVE, StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
            true, ['leader'], $first->withFreezeId('f1:issuer:2')->withFreezeAttemptId(null));
    }

    /**
     * @param ClusterProtectedMode $mode Coordinator holding the old leader's last accepted publication
     * @param FakeProtectedModeMesh $mesh Current membership and publications
     */
    private function electVisitReplica(ClusterProtectedMode $mode, FakeProtectedModeMesh $mesh): void
    {
        $mesh->disconnect($mesh->freezeSession('leader'));
        $mesh->leader = 'local';
        $mesh->location = AgentLocation::here();
        ++$mesh->term;
        $mode->onBecameLeader();
    }

    /**
     * @param string $file Node's v2 file
     * @param FreezeGateTestLiftRecordingWorkerServer $server Master holding the previous check
     * @param ClusterProtectedMode $mode Coordinator applying the close
     * @param FakeProtectedModeMesh $mesh Current membership and publications
     * @param FreezeIntent $close Accepted closed generation
     * @param bool $prepared Whether to prepare the transition in portions
     * @param bool $opened Whether a new physical stop is due
     * @param bool $continuous Whether the original check must survive
     * @param bool $settle Whether the writer already installed
     */
    private function checkVisitClose(
        string $file, FreezeGateTestLiftRecordingWorkerServer $server, ClusterProtectedMode $mode, FakeProtectedModeMesh $mesh,
        FreezeIntent $close, bool $prepared, bool $opened, bool $continuous, bool $settle,
    ): void {
        $pending = new ReflectionProperty(WorkerServer::class, 'visitRestore');
        $required = new ReflectionProperty(WorkerServer::class, 'visitRestoreRequired');
        $original = $pending->getValue($server);
        self::assertEquals(new VisitRestore(str_repeat('a', 32), 'f1:issuer:1'), $original);
        if ($settle) {
            $server->settleVisitRestore(new WorkerVisitDispatch(new FreezeGateTestAgentDaemon(null), 'abcdef0123456789', 1,
                new PlacementId('local', 1, 1), $original));
        }
        self::assertSame(!$settle, $required->getValue($server));
        $epoch = $server->visitClaimEpoch();
        $lifts = $server->liftHookCalls;
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        $next = $close->target->descriptor->freezeId;
        $this->applyVisitDecision($mode, $prepared);
        if ($opened) {
            self::assertSame([StateProtectedModeRuntime::PHASE_ACTIVATING, $next], [$view->phase, $view->freezeId]);
            self::assertNull($mesh->applied);
            $this->passes($server, 1);
            $this->applyVisitDecision($mode, $prepared);
        }
        self::assertSame($epoch + (int) $opened, $server->visitClaimEpoch());
        self::assertSame([StateProtectedModeRuntime::PHASE_ACTIVE, $next, null], [$view->phase, $view->freezeId, $view->freezeAttemptId]);
        self::assertEquals(new FreezeApplied($next, $view->phase, true), $mesh->applied);
        $occupied = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $occupied['version']);
        self::assertSame($next, $occupied['row'][StateProtectedModeRuntime::freezeId]);
        self::assertSame($view->phase, $occupied['row'][StateProtectedModeRuntime::phase]);
        self::assertArrayHasKey('visitRestore', $occupied);
        $afterClose = [$occupied['visitRestore'], $required->getValue($server), $pending->getValue($server)];
        if ($mesh->leader === 'local') {
            self::assertSame($mesh->term, $mesh->intent->term);
            self::assertSame($close->target->descriptor, $mesh->intent->target->descriptor);
            self::assertSame($view->phase, $mesh->intent->target->phase);
            self::assertTrue($mesh->intent->target->barrierClosed);
            self::assertTrue($mesh->intent->allowsRelease($original->freezeId));
            $mode->requestDisable(new ProtectedModeDisableSignalData(BackupAgent::AGENT_TYPE, null, expectedFreezeId: $next));
        } else {
            $mesh->receive($mesh->freezeSession('leader'), $close->withRelease($next, null));
        }
        $this->applyVisitDecision($mode, false);
        $this->passes($server, 1);
        $mode->tickSlaveSync(100);
        self::assertSame($lifts + 1, $server->liftHookCalls);
        self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view->phase);
        $lifted = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $lifted['version']);
        self::assertSame($view->phase, $lifted['row'][StateProtectedModeRuntime::phase]);
        self::assertArrayHasKey('visitRestore', $lifted);
        $afterLift = [$lifted['visitRestore'], $required->getValue($server), $pending->getValue($server)];
        $restarted = $this->restartVisitNode();
        self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, Hilos::$rt->hilosProtectedModeRuntime->phase);
        self::assertTrue($required->getValue($restarted));
        $expected = $continuous ? $original : null;
        $check = [$expected?->toArray(), !$continuous || !$settle, $settle ? null : $expected];
        self::assertSame([$check, $check], [$afterClose, $afterLift]);
        self::assertEquals($expected, $pending->getValue($restarted));
    }

    /**
     * @param ClusterProtectedMode $mode Follower applying the new picture
     * @param bool $prepared Whether to use the shared dispatch budget
     */
    private function applyVisitDecision(ClusterProtectedMode $mode, bool $prepared): void
    {
        $mode->onFreezeTopicChanged();
        if (!$prepared) {
            $mode->tickSlaveSync(100);
            return;
        }
        $loop = new EventLoop();
        $budget = new FreezeDispatchBudget();
        $mode->attachSlaveSyncEventLoop($loop);
        try {
            for ($turn = 0; $turn < 192 && $mode->hasSlaveSyncReadyWork(includeQueued: true); ++$turn) {
                $loop->tick();
                $mode->dispatchSlaveSyncReady(100, $budget->reduction($loop));
            }
            self::assertFalse($mode->hasSlaveSyncReadyWork(includeQueued: true));
        } finally {
            $mode->detachSlaveSyncEventLoop();
            $loop->close();
        }
    }

    /**
     * @param FreezePicture $picture Latest accepted decision on the leader link
     * @return ProtectedModeMesh Follower reading the same peer session throughout the test
     */
    private function followerMesh(FreezePicture &$picture): ProtectedModeMesh
    {
        $mesh = $this->createStub(ProtectedModeMesh::class);
        $mesh->method('freezeAuthorityId')->willReturn('leader');
        $mesh->method('freezeTerm')->willReturnCallback(static function () use (&$picture): int {
            return $picture->intent?->term ?? 1;
        });
        $mesh->method('localFreezeNodeRole')->willReturn(NodeRole::Slave);
        $peer = new PeerServer('127.0.0.1', 0, NodeIdentity::of('local', 'Local', NodeRole::Slave, []), [],
            PeerTestTls::unread(), PeerTestMarkers::shared());
        $held = new PeerNodeSession($peer, 'leader', 'session', 'start', static function (): void {});
        new ReflectionProperty(PeerNodeSession::class, 'identity')->setValue($held, NodeIdentity::of('leader', 'Leader', NodeRole::Master, []));
        $mesh->method('freezeSession')->with('leader')->willReturn($held);
        $mesh->method('freezePicture')->with($held)->willReturnCallback(static function () use (&$picture): FreezePicture {
            return $picture;
        });
        return $mesh;
    }

    /**
     * @param bool $clustered Whether this node receives clustered restore coordinates
     * @param Closure(string): void $test Test against the node's temporary freeze file
     */
    private function withVisitNode(bool $clustered, Closure $test): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'visit-restart');
        unlink($directory);
        mkdir($directory);
        $cluster = Hilos::$cluster;
        $env = Hilos::$env;
        $router = Hilos::$sr;
        $log = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        $enabled = getenv(EnvConstants::CLUSTER_ENABLED->name);
        try {
            putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $directory . '/daemon.log');
            putenv(EnvConstants::CLUSTER_ENABLED->name . '=' . ($clustered ? 'true' : 'false'));
            Hilos::$env = new EnvAccessor();
            $this->bindAppClass(FreezeGateAnalyticsHilos::class);
            RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
            $test($directory . '/' . ProtectedModeFreezeStore::FILE_NAME);
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
            Hilos::$cluster = $cluster;
            Hilos::$sr = $router;
            Hilos::$env = $env;
            putenv($enabled === false ? 'CLUSTER_ENABLED' : 'CLUSTER_ENABLED=' . $enabled);
            putenv($log === false ? 'DAEMON_LOG_FILE' : 'DAEMON_LOG_FILE=' . $log);
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    /** @return FreezeGateTestLiftRecordingWorkerServer Fresh master just after bootstrap and freezer registration */
    private function restartVisitNode(): FreezeGateTestLiftRecordingWorkerServer
    {
        Hilos::$cluster = new ClusterContext();
        $this->freeze(StateProtectedModeRuntime::PHASE_INACTIVE, null, null);
        $master = new class extends DaemonManager {
            /** @return SignalRouter Local routing without any application routes */
            protected function createSignalRouter(): SignalRouter
            {
                return new SignalRouter();
            }

            /** @return AgentManagerDaemon Node roster */
            protected function createAgentManagerDaemon(): AgentManagerDaemon
            {
                return new FreezeGateTestAgentManagerDaemon();
            }
        };
        $server = $this->buildServer(FreezeGateTestLiftRecordingWorkerServer::class, $master->getAgentManagerDaemon());
        $master->registerServer($server);
        new ReflectionMethod(DaemonManager::class, 'restoreProtectedModeFreeze')->invoke($master);
        Hilos::$cluster->registerProtectedModeAgentFreezer($server);
        return $server;
    }

    /**
     * @param DaemonProtectedModeExecutor $executor Node applying the local transition
     * @return ClusterProtectedMode Promoted leader with no remote participants
     */
    private function visitLeader(DaemonProtectedModeExecutor $executor): ClusterProtectedMode
    {
        $mesh = $this->createStub(ProtectedModeMesh::class);
        $mesh->method('freezeAuthorityId')->willReturn('local');
        $mesh->method('freezeTerm')->willReturn(1);
        $mesh->method('localFreezeNodeRole')->willReturn(NodeRole::Master);
        $mode = new ClusterProtectedMode('local', $mesh, $executor);
        $mode->onBecameLeader();
        return $mode;
    }

    /**
     * @param FreezeGateTestWorkerServer $server Server whose hold is being read
     * @return int Agents that server is still holding stopped
     */
    private function heldCount(FreezeGateTestWorkerServer $server): int
    {
        return $server->getProtectedModeAgentDiagnostics()[StateProtectedModeRuntime::stoppedAgentCount];
    }

    /**
     * Mounts the freeze row in the phase and initiator identity the case needs.
     *
     * Built through the deserialization path an inbound RT sync uses, which is the only way
     * to reach a live phase with no initiator recorded - the write actions always record one.
     *
     * @param string $phase Freeze phase to mount
     * @param ?string $initiatorType Initiator agent type recorded on the row
     * @param ?int $initiatorIndex Initiator agent index recorded on the row
     * @param ?string $attempt Attempt recorded by Backup
     * @param ?string $generation Generation recorded by the cluster
     */
    private function freeze(
        string $phase, ?string $initiatorType, ?int $initiatorIndex, ?string $attempt = null, ?string $generation = null,
    ): void {
        Hilos::$rt = new FreezeGateTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::operation => $initiatorType === BackupAgent::AGENT_TYPE ? BackupAgent::RESTORE_OPERATION : null,
            StateProtectedModeRuntime::freezeAttemptId => $attempt,
            StateProtectedModeRuntime::freezeId => $generation,
            StateProtectedModeRuntime::initiatorAgentType => $initiatorType,
            StateProtectedModeRuntime::initiatorAgentIndex => $initiatorIndex,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }

    /**
     * Takes roster steps over the server, as many as the walk under test needs.
     *
     * The freeze and the lift only queue their walk; each master pass takes one agent of it
     * (HIL-1012).
     *
     * @param FreezeGateTestWorkerServer $server Server to step
     * @param int $count Steps to take
     */
    private function passes(FreezeGateTestWorkerServer $server, int $count): void
    {
        for ($pass = 0; $pass < $count; $pass++) {
            $server->rosterStepPublic();
        }
    }

    /**
     * Empties the node's roster, standing in for the stop a live worker link completes.
     *
     * {@see WorkerServer::stopAgent()} only removes the record once it has told the hosting
     * worker, and no worker is registered here - so what the freeze remembered would be
     * indistinguishable from what it never stopped. The starts asked for so far are forgotten
     * with it, so a case reads only what the resume asked for.
     *
     * @param FreezeGateTestAgentManagerDaemon $manager Agent manager to empty
     */
    private function clearRoster(FreezeGateTestAgentManagerDaemon $manager): void
    {
        foreach (array_keys($manager->getAgents()) as $agentId) {
            $manager->removeAgent($agentId);
        }
        $manager->askedFor = [];
    }

    /**
     * @param class-string<FreezeGateTestWorkerServer> $serverClass Server class to instantiate
     * @param AgentManagerDaemon $manager Agent manager the server routes starts through
     * @return FreezeGateTestWorkerServer Server holding that manager
     */
    private function buildServer(string $serverClass, AgentManagerDaemon $manager): FreezeGateTestWorkerServer
    {
        // Skip the constructor: it reads worker env and creates a log directory that this gate
        // test does not exercise. Only the agent manager is needed.
        $server = new ReflectionClass($serverClass)->newInstanceWithoutConstructor();

        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($server, $manager);

        return $server;
    }

    /**
     * @param class-string<Hilos> $hilosClass Project facade class the per-node registry is read from
     */
    private function bindAppClass(string $hilosClass): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $hilosClass);
    }

    /**
     * @return SignalDTO Benign signal that carries nothing the delivery path reads
     */
    private function noopSignal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType('noop'),
            new SignalName('noop'),
            new SignalData([]),
        );
    }
}

/**
 * Worker server that exposes the protected start and lift paths for the gate test.
 */
class FreezeGateTestWorkerServer extends WorkerServer
{
    public function startAgentPublic(string $agentType, ?string $agentIndex = null): void
    {
        $this->startAgent($agentType, $agentIndex);
    }

    public function liftPublic(): void
    {
        $this->onProtectedModeLifted();
    }

    public function rosterStepPublic(): void
    {
        $this->advanceProtectedModeRoster();
    }

    public function publishDiagnosticsPublic(): void
    {
        $this->publishProtectedModeAgentDiagnostics();
    }

    protected function onStart(): void
    {
        // Not used in this test
    }
}

/**
 * Worker server whose lift hook records instead of starting anything, so the resume can be
 * observed apart from the hook's own default.
 */
final class FreezeGateTestLiftRecordingWorkerServer extends FreezeGateTestWorkerServer
{
    /** @var int Times the lift hook fired */
    public int $liftHookCalls = 0;

    protected function onProtectedModeLifted(): void
    {
        $this->liftHookCalls++;
    }
}

/** Actual stop/resume walks with one recording local worker connection. */
final class FreezeGateTestRosterWorkerServer extends FreezeGateTestWorkerServer
{
    /** @param WorkerClient $worker Local worker receiving the real roster's requests */
    public function addWorker(WorkerClient $worker): void
    {
        $this->addClient($worker);
    }

    /** The test exercises only the replayed roster, without application bootstrap. */
    protected function onProtectedModeLifted(): void
    {
    }
}

/** Records worker requests while the production server removes and replays actual agent records. */
final class FreezeGateTestRosterWorkerClient extends WorkerClient
{
    /** @var list<string> Agent ids the server stopped */
    public array $stopped = [];

    /** @var list<string> Agent ids the server resumed */
    public array $started = [];

    public function __construct()
    {
        $this->setWorkerIndex(1);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($this, true);
    }

    /**
     * @param string $agentType Type whose worker is asked to stop it
     * @param ?string $agentIndex Instance index, or null for a singleton
     * @param bool $keepPageMirrors Restart disposition, unused by this protected-mode fixture
     */
    public function sendAgentStop(string $agentType, ?string $agentIndex = null, bool $keepPageMirrors = false): void
    {
        $this->stopped[] = $agentIndex === null ? $agentType : $agentType . ':' . $agentIndex;
    }

    /**
     * @param string $agentType Type the worker is asked to resume
     * @param ?string $agentIndex Instance index, or null for a singleton
     * @param list<string> $liveAcceptKeys Unused browser roster
     * @param ?PlacementId $placementId Unused placement order
     * @param ?int $startSequence Unused dispatch number
     * @param ?string $masterStart Launch label for visits
     * @param ?VisitRestore $visitRestore Pending restore round
     */
    public function sendAgentStart(
        string $agentType,
        ?string $agentIndex = null,
        array $liveAcceptKeys = [],
        ?PlacementId $placementId = null,
        ?int $startSequence = null,
        ?string $masterStart = null,
        ?VisitRestore $visitRestore = null,
    ): void {
        $this->started[] = $agentIndex === null ? $agentType : $agentType . ':' . $agentIndex;
    }
}

/**
 * Agent manager whose factory answers for every type the gate test starts, and remembers it
 * was asked.
 *
 * The factory is reached only past the freeze gate, so being asked is what "the start passed
 * the gate" looks like here. The record itself no longer shows it: with no worker registered a
 * start rolls its record back (HIL-999).
 */
final class FreezeGateTestAgentManagerDaemon extends AgentManagerDaemon
{
    /** Worker index a record carries before a worker is picked for it */
    private const int UNLINKED_WORKER_INDEX = 0;

    /** @var list<string> Ids of the agents the factory was asked for, in order */
    public array $askedFor = [];

    /**
     * Registers an agent unlinked from any worker, the shape a roster entry has before its
     * worker is picked - which is what the freeze reads its roster from.
     *
     * @param string $agentType Agent type to register
     * @param ?string $agentIndex Agent index to register
     */
    public function registerUnlinked(string $agentType, ?string $agentIndex): void
    {
        $this->createAndAddAgent($agentType, $agentIndex, self::UNLINKED_WORKER_INDEX, false);
    }

    /**
     * @param string $agentId Agent id to look for
     * @return bool True when the factory was asked for that agent
     */
    public function wasAskedFor(string $agentId): bool
    {
        return in_array($agentId, $this->askedFor, true);
    }

    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        $this->askedFor[] = $agentIndex === null ? $agentType : "{$agentType}:{$agentIndex}";

        return new FreezeGateTestAgentDaemon($agentIndex);
    }
}

/**
 * Agent daemon that requires nothing, so only the freeze gate decides its fate.
 */
final class FreezeGateTestAgentDaemon extends AbstractAgentDaemon
{
    public function __construct(?string $agentIndex)
    {
        $this->agentIndex = $agentIndex;
    }

    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }

    public function sendToUser(AgentMessageDTOInterface $message): void
    {
        // Not used in this test
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the freeze row.
 */
final class FreezeGateTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/**
 * Project facade whose registry declares one per-node agent, for the default lift hook.
 *
 * Abstract because only its registry constant is read: the hook never builds a database.
 */
abstract class FreezeGateTestHilos extends Hilos
{
    public const array AGENTS = [
        'presence' => [AgentRegistryKey::SCOPE => AgentScope::NODE],
    ];
}

/** Project with a restart check for the visit writer. */
abstract class FreezeGateAnalyticsHilos extends FreezeGateTestHilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];
}
