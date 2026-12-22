<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\CommandConstants;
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
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Cluster\ClusterContext;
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
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\Row\RtRowDescriptor;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Server\AwaitingWorkerAgent;
use Hilos\Socket\Client\WorkerClient;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;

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
        $mesh = $this->createStub(ProtectedModeMesh::class);
        $mesh->method('freezeAuthorityId')->willReturn('leader');
        $mesh->method('freezeTerm')->willReturn(1);
        $mesh->method('localFreezeNodeRole')->willReturn(NodeRole::Slave);
        $peer = new PeerServer('127.0.0.1', 0, NodeIdentity::of('local', 'Local', NodeRole::Slave, []), [],
            PeerTestTls::unread(), PeerTestMarkers::shared());
        $held = new PeerNodeSession($peer, 'leader', 'session', 'start', static function (): void {});
        new ReflectionProperty(PeerNodeSession::class, 'identity')->setValue($held, NodeIdentity::of('leader', 'Leader', NodeRole::Master, []));
        $mesh->method('freezeSession')->with('leader')->willReturn($held);
        $picture = new FreezePicture(null, null);
        $mesh->method('freezePicture')->with($held)->willReturnCallback(static function () use (&$picture): FreezePicture {
            return $picture;
        });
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
     */
    private function freeze(string $phase, ?string $initiatorType, ?int $initiatorIndex): void
    {
        Hilos::$rt = new FreezeGateTestRtContext();
        Hilos::$rt->mountFeatureItem(StateProtectedModeRuntime::RT_ITEM, StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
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
     */
    public function sendAgentStart(
        string $agentType,
        ?string $agentIndex = null,
        array $liveAcceptKeys = [],
        ?PlacementId $placementId = null,
    ): void
    {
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
