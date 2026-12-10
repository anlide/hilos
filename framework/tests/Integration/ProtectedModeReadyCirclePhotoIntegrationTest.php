<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\Topic\FreezePartData;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\ProtectedMode\ClusterProtectedMode;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeMesh;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\WorkerCircleOutput;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\Socket\Worker\WorkerDaemonClient;
use ReflectionMethod;
use Socket;
use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeReadyDTO;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\AgentCreationFailedException;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Log\AgentLogStream;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\ProtectedModeWorkerDispatch;
use Hilos\ProtectedMode\ProtectedModeSwitch;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\ProtectedMode\ProtectedModeRequestOutcome;
use Hilos\Socket\Worker\DTO\ProtectedModeRequestOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeRequestDTO;
use PHPUnit\Framework\Attributes\TestWith;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use RuntimeException;

/**
 * The verifier circle is photographed by the worker's ready relay, for whichever agent asked for
 * the freeze (HIL-1118).
 *
 * The initiator here is a plain agent - neither the backup agent nor the test drive - whose ready
 * hook does nothing but answer, the way the test drive answers its enter. That is the point of
 * the case: no agent sends the circle any more, so an agent that knows nothing about it has to
 * get it all the same, and it has to leave before whatever the hook queues next.
 *
 * The worker's read guard is on, and the reads are confirmed the way a master would confirm
 * them: the framework's process-wide list is declared and its answers marked ready, and no agent
 * declares anything. That is the refusal HIL-1096 found - the circle read in a worker its one
 * declaring agent did not share. An unconfirmed read is logged as a refusal and still sends an
 * empty photograph so a direct verification window can finish opening.
 */
final class ProtectedModeReadyCirclePhotoIntegrationTest extends HilosSessionIntegrationTestCase
{
    private const string TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private const int CREATED_AT = 1785575700000;

    /** Well past any run of this suite: these cases are about live sessions, not about expiry. */
    private const int EXPIRES_AT = 2103873300000;

    private const int MEMBER_USER_ID = 41;

    private const string EMAIL_TYPE = 'password';

    private const string MEMBER_EMAIL = 'ann@example.test';

    /** Index the initiator is hosted under, so the frame is seen to carry it as a number. */
    private const string INITIATOR_INDEX = '3';

    private const string FREEZE_ID = 'photo-generation';

    /** @var ?RtContext Runtime context to restore after the test */
    private ?RtContext $previousRt = null;

    /** Directory the worker's main log and the agents' streams are written to */
    private string $logDirectory = '';

    /**
     * @throws HilosException When the schema reset or the context build fails
     */
    protected function setUp(): void
    {
        parent::setUp();

        self::runCircleStub(down: true);
        self::runCircleStub(down: false);

        $this->previousRt = Hilos::$rt;
        $rt = new ReadyCirclePhotoRtContext();
        $rt->configure();
        Hilos::$rt = $rt;
        $this->mountClosedFreeze(self::FREEZE_ID);

        $this->logDirectory = sys_get_temp_dir() . '/hilos-ready-circle-photo-' . getmypid();
        if (!is_dir($this->logDirectory)) {
            mkdir($this->logDirectory, 0777, true);
        }
        Logger::setLogFile($this->logDirectory . '/main.log');

        // A worker, as the relay runs in one: nothing is read that was not declared and confirmed.
        // The two collections the photograph resolves people and sessions through are confirmed
        // for every case; the circle is left to the case, because its readiness is what one of
        // them is about.
        SourceInterestRegistry::readsWhatIsDelivered();
        Hilos::$db->declareProcessWideReads();
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::identities);
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::sessions);
    }

    /**
     * @throws HilosException When dropping the stub table fails
     */
    protected function tearDown(): void
    {
        // The relay leaves the agent it addressed as the current one, as the worker loop would
        // until its next frame; left standing, every later case would write as that agent.
        ExecutionContext::setCurrentAgentId(null);
        SourceInterestRegistry::readsWhatItMounts();
        foreach (Hilos::$db->processWideReadKeys() as $collectionKey) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::feature($collectionKey));
        }

        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);

        Hilos::$rt = $this->previousRt;
        Hilos::$sr = null;
        self::runCircleStub(down: true);

        parent::tearDown();
    }

    /**
     * @throws HilosException When a step against the database fails
     * @throws AgentCreationFailedException When the initiator cannot be hosted
     */
    public function testANamedMemberOnlineIsPhotographedForTheInitiatorBeforeItsHook(): void
    {
        $this->seedMemberOnline();
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);

        $manager->answerEnable($initiator, self::FREEZE_ID);

        $signals = self::drainQueuedSignals();
        $this->assertSame(
            [SignalTypeConstants::PROTECTED_MODE_CIRCLE, SignalTypeConstants::COMMAND_REPLY],
            self::typesOf($signals),
            'The circle leaves first: a caller told the node is frozen reads it already admitted',
        );
        $circle = $signals[0];
        $this->assertSame(SignalSource::AGENT, $circle->signalSource->getSource());
        $this->assertSame(ReadyCirclePhotoTestAgent::AGENT_TYPE, $circle->signalSource->getType());
        $this->assertSame(self::INITIATOR_INDEX, $circle->signalSource->getIndex());
        $this->assertInstanceOf(ProtectedModeCircleSignalData::class, $circle->data);
        $this->assertSame(ReadyCirclePhotoTestAgent::AGENT_TYPE, $circle->data->initiatorAgentType);
        $this->assertSame((int)self::INITIATOR_INDEX, $circle->data->initiatorAgentIndex);
        $this->assertSame(1, $circle->data->namedCount);
        $this->assertSame([ProtectedModeRuntime::hashSessionToken(self::TOKEN)], $circle->data->sessionTokenHashes);
        $this->assertSame(1, $initiator->readyCalls);

        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        $this->assertTrue(socket_set_nonblock($sockets[0]));
        $this->assertTrue(socket_set_nonblock($sockets[1]));
        $worker = new class ($sockets[0]) extends WorkerDaemonClient {
            public function __construct(Socket $socket)
            {
                $this->socket = $socket;
                $this->state = DaemonConnectionState::CONNECTED;
            }
        };
        $server = new class extends WorkerServer {
            public function __construct()
            {
            }

            protected function onStart(): void
            {
            }
        };
        $master = new WorkerClient($sockets[1], $this->createStub(AgentManagerDaemon::class), $server);
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            ExecutionContext::setCurrentAgentId(null);
            Hilos::$rt->mountFeatureRuntime([]);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $this->assertNotNull($view);
            $view->actions->enterActivating(new ProtectedModeQuiesceData(
                'restore', ReadyCirclePhotoTestAgent::AGENT_TYPE, (int)self::INITIATOR_INDEX,
                null, null, self::FREEZE_ID, ReadyCirclePhotoTestAgent::ATTEMPT_ID,
            ), null);
            $view->actions->enterActive();
            $work = $server->circleWork();
            $mode = new StandaloneProtectedMode(new DaemonProtectedModeExecutor(circleWork: $work));
            $mode->adoptStandingFreeze();
            Hilos::$cluster->registerProtectedMode($mode);

            $this->assertSame([], $view->circleSessionTokenHashes);
            $manager->useDaemonConnection($worker);
            foreach ([1, 2] as $requestId) {
                self::drainQueuedSignals();
                if ($requestId === 2) {
                    $manager->answerEnable($initiator, self::FREEZE_ID);
                    $signals = self::drainQueuedSignals();
                    $this->assertSame([SignalTypeConstants::COMMAND_REPLY], self::typesOf($signals));
                    $manager->useDaemonConnection($worker);
                }
                Hilos::$sr->queueSignalEnvelope($circle);
                new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($manager);
                // This carrier shares a process between the ready hook and the daemon truth source.
                ExecutionContext::setCurrentAgentId(null);
                for ($turn = 0; $turn < 128 && ($worker->hasPendingWrite() || $work->hasWork()); ++$turn) {
                    $worker->write();
                    $master->read();
                    $work->advance(new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES));
                }
                $master->write();
                $worker->read();

                $outcome = $worker->getNextMessage();
                $this->assertInstanceOf(ProtectedModeWindowOutcomeDTO::class, $outcome, 'Missing outcome for photograph ' . $requestId);
                $this->assertSame($requestId, $outcome->requestId);
                $this->assertSame(DeliveryOutcome::Done, $outcome->outcome, $outcome->describe());
                $this->assertNull($worker->getNextMessage());
                $this->assertSame(1, $view->circleNamedCount);
                $this->assertSame([ProtectedModeRuntime::hashSessionToken(self::TOKEN)], $view->circleSessionTokenHashes);
            }
            $this->assertSame(2, $initiator->readyCalls);
        } finally {
            $worker->close();
            $master->close();
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
            Hilos::$cluster = $previousCluster;
        }

    }

    /**
     * @throws HilosException When a step against the database fails
     * @throws AgentCreationFailedException When the initiator cannot be hosted
     */
    public function testANamedMemberNobodyCanSeeOnlineTravelsAsACountAndIsWrittenDown(): void
    {
        // Named, proved, but no tab open: the count still travels, because afterwards it is the
        // only thing that tells "nobody named was online" from "nobody was named".
        self::seedCircle(self::EMAIL_TYPE, self::MEMBER_EMAIL);
        self::seedIdentity(self::MEMBER_USER_ID, self::EMAIL_TYPE, self::MEMBER_EMAIL);
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);

        $manager->answerEnable($initiator, self::FREEZE_ID);

        $signals = self::drainQueuedSignals();
        $this->assertSame(
            [SignalTypeConstants::PROTECTED_MODE_CIRCLE, SignalTypeConstants::COMMAND_REPLY],
            self::typesOf($signals),
        );
        $this->assertInstanceOf(ProtectedModeCircleSignalData::class, $signals[0]->data);
        $this->assertSame(1, $signals[0]->data->namedCount);
        $this->assertSame([], $signals[0]->data->sessionTokenHashes);
        $this->assertStringContainsString(
            'Verifier circle admitted 0 of 1 named member(s)',
            $this->agentLog($initiator, errorStream: false),
        );
    }

    /**
     * @throws HilosException When a step against the database fails
     * @throws AgentCreationFailedException When the initiator cannot be hosted
     */
    public function testACircleThatNamesNobodySendsEmptyPhotoBeforeTheHookReply(): void
    {
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $initiator->reportProgressWhenReady = true;

        $this->answerEnableOnIpc($manager, $initiator);
        $signals = self::drainQueuedSignals();
        $this->mountClosedFreeze('previous-generation');
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            $view->actions->updateProgressEpoch('previous-epoch');
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        }
        self::drainQueuedSignals();
        $initiator->markProgress();

        array_push($signals, ...self::drainQueuedSignals());
        $this->assertSame(
            [
                SignalTypeConstants::PROTECTED_MODE_CIRCLE,
                SignalTypeConstants::PROTECTED_MODE_PROGRESS,
                SignalTypeConstants::COMMAND_REPLY,
                SignalTypeConstants::PROTECTED_MODE_PROGRESS,
            ],
            self::typesOf($signals),
        );
        $this->assertInstanceOf(ProtectedModeCircleSignalData::class, $signals[0]->data);
        $this->assertSame(0, $signals[0]->data->namedCount);
        $this->assertSame(self::FREEZE_ID, $signals[0]->data->freezeId);
        $this->assertSame([], $signals[0]->data->sessionTokenHashes);
        $output = new WorkerCircleOutput(1, $signals[0]->data);
        $request = $output->advance(new RtWorkBudget());
        $this->assertNotNull($request);
        $restored = WorkerDTO::factoryWorkerDTO($request->toJson());
        $this->assertInstanceOf(WorkerProtectedModeCircleDTO::class, $restored);
        $this->assertTrue($restored->last);
        $photo = ProtectedModeCircleSignalData::fromJson(FreezePartData::decode($restored->data));
        $this->assertSame(self::FREEZE_ID, $photo->freezeId);
        $this->assertSame(0, $photo->namedCount);
        $this->assertSame([], $photo->sessionTokenHashes);
        $this->assertSame($request->deadlineAtMs, $restored->deadlineAtMs);
        $this->assertInstanceOf(ProtectedModeProgressSignalData::class, $signals[1]->data);
        $this->assertSame(self::FREEZE_ID, $signals[1]->data->freezeId);
        $this->assertNull($signals[1]->data->progressEpoch);
        $this->assertInstanceOf(ProtectedModeProgressSignalData::class, $signals[3]->data);
        $this->assertSame('previous-generation', $signals[3]->data->freezeId);
        $this->assertSame('previous-epoch', $signals[3]->data->progressEpoch);
        $this->assertSame(1, $initiator->readyCalls);
    }

    #[TestWith([true], 'before its RT turn')]
    #[TestWith([false], 'queued for IPC write')]
    public function testRevokedReadySendsUnknownOnTheOriginalIpc(bool $revokeBeforeDispatch): void
    {
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);

        $this->answerEnableOnIpc($manager, $initiator, $revokeBeforeDispatch);

        $this->assertSame([], self::drainQueuedSignals());
        $this->assertSame(0, $initiator->readyCalls);
    }

    /**
     * @throws HilosException When a step against the database fails
     * @throws AgentCreationFailedException When the initiator cannot be hosted
     */
    public function testACircleWhoseReadinessHasNotArrivedLogsRefusalAndSendsEmptyPhoto(): void
    {
        // Somebody is named and online, but the read is not confirmed. The log distinguishes
        // this refusal from a genuinely empty circle; the empty frame completes a direct window.
        $this->seedMemberOnline();
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);

        $manager->answerEnable($initiator, self::FREEZE_ID);

        $signals = self::drainQueuedSignals();
        $this->assertSame(
            [SignalTypeConstants::PROTECTED_MODE_CIRCLE, SignalTypeConstants::COMMAND_REPLY],
            self::typesOf($signals),
        );
        $this->assertInstanceOf(ProtectedModeCircleSignalData::class, $signals[0]->data);
        $this->assertSame(0, $signals[0]->data->namedCount);
        $this->assertSame([], $signals[0]->data->sessionTokenHashes);
        $this->assertSame(1, $initiator->readyCalls);
        $this->assertStringContainsString(
            'Protected mode cannot photograph the verifier circle here: ',
            $this->agentLog($initiator, errorStream: true),
        );
    }

    /**
     * @throws HilosException When a step against the database fails
     * @throws AgentCreationFailedException When the initiator cannot be hosted
     */
    public function testAnOutcomeForAReplacedInstancePhotographsNothing(): void
    {
        $this->seedMemberOnline();
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $manager = new ReadyCirclePhotoTestManager();
        $hosted = $manager->hostAgent(self::INITIATOR_INDEX);

        $requestId = $manager->dispatchEnable($hosted);
        $replacement = $manager->replaceAgent($hosted);
        $manager->reply($hosted->getId(), $requestId, self::FREEZE_ID);

        $this->assertNotSame($hosted, $replacement);
        $this->assertSame([], self::drainQueuedSignals(), 'An outcome for a departed instance takes no photograph');
        $this->assertSame(0, $hosted->readyCalls);
        $this->assertSame(0, $replacement->readyCalls);
    }

    #[TestWith([null], 'released before queue drain')]
    #[TestWith(['next-generation'], 'replaced before queue drain')]
    public function testTheQueuedLegacyRepeatKeepsTheGenerationItsAgentObserved(?string $laterFreezeId): void
    {
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $client = new ReadyCirclePhotoWorkerClient();
        $initiator->enable('repeat-attempt');

        if ($laterFreezeId === null) {
            Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        } else {
            $this->mountClosedFreeze($laterFreezeId);
        }
        $manager->dispatchQueuedRequests($client);

        $frame = WorkerDTO::factoryWorkerDTO($client->request->toJson());
        $this->assertInstanceOf(WorkerProtectedModeEnableDTO::class, $frame);
        $this->assertSame(self::FREEZE_ID, $frame->data->expectedFreezeId);
        $this->assertSame('repeat-attempt', $frame->data->freezeAttemptId);
    }

    public function testTheQueueDoesNotBindAnEnableToAFreezeThatAppearedAfterItWasRequested(): void
    {
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $client = new ReadyCirclePhotoWorkerClient();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        $initiator->enable('new-attempt');
        $this->mountClosedFreeze(self::FREEZE_ID);
        $manager->dispatchQueuedRequests($client);

        $frame = WorkerDTO::factoryWorkerDTO($client->request->toJson());
        $this->assertInstanceOf(WorkerProtectedModeEnableDTO::class, $frame);
        $this->assertNull($frame->data->expectedFreezeId);
    }

    #[TestWith([true], 'named circle')]
    #[TestWith([false], 'empty circle')]
    public function testARepeatAfterRevokedReadyPhotographsTheCircleOnceBeforeItsHook(bool $named): void
    {
        if ($named) {
            $this->seedMemberOnline();
        }
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $this->answerEnableOnIpc($manager, $initiator, revokeBeforeDispatch: false);
        $this->assertSame([], self::drainQueuedSignals());
        $this->assertSame(0, $initiator->readyCalls);

        $client = new ReadyCirclePhotoWorkerClient();
        $manager->sendEnable($initiator, $client, 'repeat-attempt');
        $this->assertInstanceOf(WorkerProtectedModeEnableDTO::class, $client->request);
        $this->assertSame(self::FREEZE_ID, $client->request->data->expectedFreezeId);
        $manager->reply($initiator->getId(), $client->request->requestId, self::FREEZE_ID);
        $signals = self::drainQueuedSignals();
        $this->assertSame(
            [SignalTypeConstants::PROTECTED_MODE_CIRCLE, SignalTypeConstants::COMMAND_REPLY],
            self::typesOf($signals),
        );
        $this->assertInstanceOf(ProtectedModeCircleSignalData::class, $signals[0]->data);
        $this->assertSame(self::FREEZE_ID, $signals[0]->data->freezeId);
        $this->assertSame($named ? 1 : 0, $signals[0]->data->namedCount);
        $this->assertSame($named ? [ProtectedModeRuntime::hashSessionToken(self::TOKEN)] : [], $signals[0]->data->sessionTokenHashes);
        $this->assertSame(1, $initiator->readyCalls);

        // The previous photograph has left the signal queue. Its RT echo has yet to arrive.
        $manager->sendEnable($initiator, $client, 'next-repeat-attempt');
        $this->assertInstanceOf(WorkerProtectedModeEnableDTO::class, $client->request);
        $this->assertSame(self::FREEZE_ID, $client->request->data->expectedFreezeId);
        $manager->reply($initiator->getId(), $client->request->requestId, self::FREEZE_ID);
        $this->assertSame([SignalTypeConstants::COMMAND_REPLY], self::typesOf(self::drainQueuedSignals()));
        $this->assertSame(2, $initiator->readyCalls);
    }

    #[TestWith([true], 'named circle')]
    #[TestWith([false], 'empty circle')]
    public function testARepeatUsesTheStandingPhotographAfterTheSameFreezeIsReinstalled(bool $named): void
    {
        if ($named) {
            $this->seedMemberOnline();
        }
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $manager->answerEnable($initiator, self::FREEZE_ID);
        $signals = self::drainQueuedSignals();
        $this->assertSame(
            [SignalTypeConstants::PROTECTED_MODE_CIRCLE, SignalTypeConstants::COMMAND_REPLY],
            self::typesOf($signals),
        );
        $photo = $signals[0]->data;
        $this->assertInstanceOf(ProtectedModeCircleSignalData::class, $photo);
        $this->assertSame($named ? 1 : 0, $photo->namedCount);

        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $view->actions->admitCircle(new VerifierCircleSnapshot($photo->namedCount, $photo->sessionTokenHashes, $photo->freezeId));
            $view->actions->importLocalFreeze(new LocalFreezeState(
                new ProtectedModeQuiesceData(
                    'restore',
                    ReadyCirclePhotoTestAgent::AGENT_TYPE,
                    (int)self::INITIATOR_INDEX,
                    null,
                    null,
                    self::FREEZE_ID,
                    ReadyCirclePhotoTestAgent::ATTEMPT_ID,
                ),
                ProtectedModeRuntime::ENTRY_MODE_FREEZE,
                ProtectedModeRuntime::PHASE_ACTIVE,
            ));
            $this->assertTrue($view->circlePhotographed);
            $this->assertSame($photo->namedCount, $view->circleNamedCount);
            $this->assertSame($photo->sessionTokenHashes, $view->circleSessionTokenHashes);
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        }
        self::drainQueuedSignals();

        // A newly placed worker has the RT evidence and no local send history.
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $this->answerEnableOnIpc($manager, $initiator, attemptId: 'repeat-attempt', expectedFreezeId: self::FREEZE_ID);

        $this->assertSame([SignalTypeConstants::COMMAND_REPLY], self::typesOf(self::drainQueuedSignals()));
        $this->assertSame(1, $initiator->readyCalls);
    }

    public function testTheSameTypedAttemptDoesNotQueueASecondEmptyPhotograph(): void
    {
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $client = new ReadyCirclePhotoWorkerClient();
        $outcomes = [];
        $onOutcome = static function (ProtectedModeRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome->outcome;
        };

        $manager->sendEnable($initiator, $client, onOutcome: $onOutcome);
        $manager->reply($initiator->getId(), $client->request->requestId, self::FREEZE_ID);
        $signals = self::drainQueuedSignals();
        $this->assertSame([SignalTypeConstants::PROTECTED_MODE_CIRCLE], self::typesOf($signals));
        $this->assertInstanceOf(ProtectedModeCircleSignalData::class, $signals[0]->data);
        $this->assertSame(self::FREEZE_ID, $signals[0]->data->freezeId);
        $this->assertSame(0, $signals[0]->data->namedCount);
        $this->assertSame([], $signals[0]->data->sessionTokenHashes);

        $manager->sendEnable($initiator, $client, onOutcome: $onOutcome);
        $this->assertNull($client->request->data->expectedFreezeId);
        $manager->reply($initiator->getId(), $client->request->requestId, self::FREEZE_ID);

        $this->assertSame([DeliveryOutcome::Done, DeliveryOutcome::Done], $outcomes);
        $this->assertSame([], self::drainQueuedSignals());
    }

    public function testATypedEnableCannotUseTheStandingFreezeOfAnotherAttempt(): void
    {
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $results = [];
        $this->answerEnableOnIpc(
            $manager,
            $initiator,
            attemptId: 'typed-attempt',
            onOutcome: static function (ProtectedModeRequestOutcome $outcome) use (&$results): void {
                $results[] = $outcome;
            },
        );

        $this->assertSame([DeliveryOutcome::Unknown], array_column($results, 'outcome'));
        $this->assertSame([], self::drainQueuedSignals());
        $this->assertSame(0, $initiator->readyCalls);
    }

    public function testTheStandaloneLegacyHookCanRepeatItsStandingEnableOnTheSameIpc(): void
    {
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $this->withLiveIpc(function (
            ReadyCirclePhotoTestManager $manager,
            ReadyCirclePhotoTestAgent $initiator,
            ReadyCirclePhotoConnectedClient $worker,
            WorkerClient $master,
        ): void {
            $mode = new StandaloneProtectedMode(new DaemonProtectedModeExecutor());
            Hilos::$cluster->registerProtectedMode($mode);
            $stopper = $this->createMock(ProtectedModeAgentFreezer::class);
            $stopper->expects(self::once())->method('stopAgentsForProtectedMode')
                ->with(ReadyCirclePhotoTestAgent::AGENT_TYPE, self::INITIATOR_INDEX);
            Hilos::$cluster->registerProtectedModeAgentFreezer($stopper);

            $manager->sendEnable($initiator, $worker);
            $worker->write();
            $master->read();
            $mode->onRosterStopped();
            $first = $this->receiveIpcEnable($manager, $worker, $master);
            self::assertSame(DeliveryOutcome::Done, $first->result->outcome);
            self::assertNull($first->result->freezeId);
            self::assertSame(1, $first->requestId);
            self::assertSame(
                [SignalTypeConstants::PROTECTED_MODE_CIRCLE, SignalTypeConstants::COMMAND_REPLY],
                self::typesOf(self::drainQueuedSignals()),
            );

            $manager->sendEnable($initiator, $worker, 'legacy-repeat');
            $worker->write();
            $master->read();
            $repeat = $this->receiveIpcEnable($manager, $worker, $master);
            self::assertSame(DeliveryOutcome::Done, $repeat->result->outcome);
            self::assertSame(2, $repeat->requestId);
            self::assertSame([SignalTypeConstants::COMMAND_REPLY], self::typesOf(self::drainQueuedSignals()));
            self::assertSame(2, $initiator->readyCalls);

            $typed = [];
            $manager->sendEnable($initiator, $worker, 'typed-restore', static function (ProtectedModeRequestOutcome $outcome) use (&$typed): void {
                $typed[] = $outcome->outcome;
            });
            $worker->write();
            $master->read();
            $this->receiveIpcEnable($manager, $worker, $master);
            self::assertSame([DeliveryOutcome::Unknown], $typed);
            self::assertSame(2, $initiator->readyCalls);
            self::assertSame([], self::drainQueuedSignals());
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            self::assertSame(ProtectedModeRuntime::PHASE_ACTIVE, $view->phase);
            self::assertSame(ReadyCirclePhotoTestAgent::ATTEMPT_ID, $view->freezeAttemptId);
        });
    }

    public function testAnExpiredPhotographIsReplacedBeforeTheNextLegacyReadyHook(): void
    {
        SourceInterestRegistry::markReady(SourceChange::KIND_DB, HilosDbContext::verifierCircle);
        $node = 'photo-leader';
        $settings = [
            EnvConstants::CLUSTER_ENABLED->name => 'true',
            EnvConstants::CLUSTER_NODE_ID->name => $node,
            EnvConstants::CLUSTER_NODE_NAME->name => $node,
            EnvConstants::CLUSTER_NODE_ROLE->name => NodeRole::Master->value,
        ];
        $previous = [];
        foreach ($settings as $key => $value) {
            $previous[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        try {
            $this->withLiveIpc(function (
                ReadyCirclePhotoTestManager $manager,
                ReadyCirclePhotoTestAgent $initiator,
                ReadyCirclePhotoConnectedClient $worker,
                ReadyCirclePhotoMasterClient $master,
                WorkerCircleWork $work,
            ) use ($node): void {
                $mesh = $this->createStub(ProtectedModeMesh::class);
                $mesh->method('freezeTerm')->willReturn(1);
                $mesh->method('freezeAuthorityId')->willReturn($node);
                $mesh->method('localFreezeNodeRole')->willReturn(NodeRole::Master);
                $mesh->method('localStart')->willReturn('photo-start');
                $mesh->method('locateAgent')->willReturn(AgentLocation::here());
                $mode = new ClusterProtectedMode($node, $mesh, new DaemonProtectedModeExecutor());
                $input = null;
                $mesh->method('localFreezeWindowInput')->willReturnCallback(static function () use (&$input): ?FreezeWindowInput {
                    return $input;
                });
                $mesh->method('retainLocalFreezeWindowInput')->willReturnCallback(
                    static function (?FreezeWindowInput $retained) use (&$input, $mode): void {
                        $input = $retained;
                        $mode->onFreezeTopicChanged(windowChanged: true);
                    },
                );
                Hilos::$cluster->registerProtectedMode($mode);
                $mode->onBecameLeader();
                $mode->tickSlaveSync(100);
                $manager->sendEnable($initiator, $worker);
                $worker->write();
                $master->read();
                $mode->tickSlaveSync(100);
                $mode->onRosterStopped();
                $mode->tickSlaveSync(100);
                $mode->tickSlaveSync(100);
                $first = $this->receiveIpcEnable($manager, $worker, $master);
                self::assertSame(DeliveryOutcome::Done, $first->result->outcome);
                $generation = $first->result->freezeId;
                self::assertNotNull($generation);

                foreach ([1 => DeliveryOutcome::Expired, 2 => DeliveryOutcome::Done] as $requestId => $expected) {
                    $signals = self::drainQueuedSignals();
                    self::assertSame(
                        [SignalTypeConstants::PROTECTED_MODE_CIRCLE, SignalTypeConstants::COMMAND_REPLY],
                        self::typesOf($signals),
                    );
                    $photo = $signals[0]->data;
                    self::assertInstanceOf(ProtectedModeCircleSignalData::class, $photo);
                    self::assertSame($generation, $photo->freezeId);
                    self::assertSame(0, $photo->namedCount);
                    self::assertSame([], $photo->sessionTokenHashes);
                    self::assertSame($requestId, $initiator->readyCalls);
                    Hilos::$sr->queueSignalEnvelope($signals[0]);
                    $manager->dispatchQueuedRequests($worker);
                    $worker->write();
                    $master->now = $expected === DeliveryOutcome::Expired ? $photo->deadlineAtMs : null;
                    $master->read();
                    for ($turn = 0; $turn < 128 && ($worker->hasPendingWrite() || $work->hasWork()); ++$turn) {
                        $worker->write();
                        $master->read();
                        $work->advance(new RtWorkBudget());
                    }
                    $master->write();
                    $worker->read();
                    $outcome = $worker->getNextMessage();
                    self::assertInstanceOf(ProtectedModeWindowOutcomeDTO::class, $outcome);
                    self::assertSame($requestId, $outcome->requestId);
                    self::assertSame($expected, $outcome->outcome);
                    self::assertNull($worker->getNextMessage());
                    $manager->handleDaemonMessage($outcome);
                    self::assertTrue($worker->isConnected());
                    if ($expected === DeliveryOutcome::Expired) {
                        self::assertNull($input);
                        self::assertFalse(Hilos::$rt->hilosProtectedModeRuntime->circlePhotographed);
                    } else {
                        self::assertSame([], $input->initiator->circle->sessionTokenHashes);
                    }

                    $manager->sendEnable($initiator, $worker, 'repeat-' . $requestId);
                    $worker->write();
                    $master->read();
                    $mode->tickSlaveSync(100);
                    $mode->tickSlaveSync(100);
                    $repeat = $this->receiveIpcEnable($manager, $worker, $master);
                    self::assertSame($requestId + 1, $repeat->requestId);
                    self::assertSame(DeliveryOutcome::Done, $repeat->result->outcome);
                    self::assertSame($generation, $repeat->result->freezeId);
                }

                self::assertSame([SignalTypeConstants::COMMAND_REPLY], self::typesOf(self::drainQueuedSignals()));
                self::assertTrue(Hilos::$rt->hilosProtectedModeRuntime->circlePhotographed);
                self::assertSame(3, $initiator->readyCalls);
            });
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    /**
     * @param Closure(ReadyCirclePhotoTestManager, ReadyCirclePhotoTestAgent, ReadyCirclePhotoConnectedClient,
     *     ReadyCirclePhotoMasterClient, WorkerCircleWork): void $test Real worker and daemon transport in one fixture
     */
    private function withLiveIpc(Closure $test): void
    {
        $manager = new ReadyCirclePhotoTestManager();
        $initiator = $manager->hostAgent(self::INITIATOR_INDEX);
        $roster = $this->createStub(AgentManagerDaemon::class);
        $roster->method('buildAgentId')->willReturn($initiator->getId());
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[0]);
        socket_set_nonblock($sockets[1]);
        $work = new WorkerCircleWork();
        $server = $this->createStub(WorkerServer::class);
        $server->method('circleWork')->willReturn($work);
        $master = new ReadyCirclePhotoMasterClient($sockets[0], $roster, $server);
        $worker = new ReadyCirclePhotoConnectedClient($sockets[1]);
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            $test($manager, $initiator, $worker, $master, $work);
        } finally {
            $worker->close();
            $master->close();
            RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
            Hilos::$cluster = $previousCluster;
        }
    }

    private function receiveIpcEnable(
        ReadyCirclePhotoTestManager $manager,
        ReadyCirclePhotoConnectedClient $worker,
        WorkerClient $master,
    ): ProtectedModeRequestOutcomeDTO {
        foreach (self::drainQueuedSignals() as $signal) {
            if ($signal instanceof ProtectedModeWorkerDispatch) {
                $signal->send();
            }
        }
        $master->write();
        $worker->read();
        $frame = $worker->getNextMessage();
        self::assertInstanceOf(ProtectedModeRequestOutcomeDTO::class, $frame);
        self::assertNull($worker->getNextMessage());
        $manager->handleDaemonMessage($frame);
        return $frame;
    }

    private function mountClosedFreeze(string $freezeId): void
    {
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::fromRow([
            ...ProtectedModeRuntime::create()->toArray(),
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE,
            ProtectedModeRuntime::entryMode => ProtectedModeRuntime::ENTRY_MODE_FREEZE,
            ProtectedModeRuntime::operation => 'restore',
            ProtectedModeRuntime::freezeId => $freezeId,
            ProtectedModeRuntime::freezeAttemptId => ReadyCirclePhotoTestAgent::ATTEMPT_ID,
            ProtectedModeRuntime::initiatorAgentType => ReadyCirclePhotoTestAgent::AGENT_TYPE,
            ProtectedModeRuntime::initiatorAgentIndex => (int)self::INITIATOR_INDEX,
        ]));
    }

    private function answerEnableOnIpc(
        ReadyCirclePhotoTestManager $manager,
        ReadyCirclePhotoTestAgent $initiator,
        ?bool $revokeBeforeDispatch = null,
        string $attemptId = ReadyCirclePhotoTestAgent::ATTEMPT_ID,
        ?string $expectedFreezeId = null,
        ?Closure $onOutcome = null,
    ): void {
        $permitted = true;
        $switch = $this->createMock(ProtectedModeSwitch::class);
        $switch->expects(self::once())->method('requestEnable')->willReturnCallback(
            static function (ProtectedModeEnableSignalData $data, int $deadlineAtMs, PeerRequestReply $reply) use (
                &$permitted, $attemptId, $expectedFreezeId,
            ): void {
                self::assertSame(ReadyCirclePhotoTestAgent::AGENT_TYPE, $data->initiatorAgentType);
                self::assertSame($attemptId, $data->freezeAttemptId);
                self::assertSame($expectedFreezeId, $data->expectedFreezeId);
                $reply->done(new PeerProtectedModeReadyDTO(self::FREEZE_ID), static function () use (&$permitted): bool {
                    return $permitted;
                });
            },
        );
        $roster = $this->createStub(AgentManagerDaemon::class);
        $roster->method('buildAgentId')->willReturn($initiator->getId());
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        socket_set_nonblock($sockets[0]);
        socket_set_nonblock($sockets[1]);
        $server = $this->createStub(WorkerServer::class);
        $server->method('circleWork')->willReturn(new WorkerCircleWork());
        $master = new WorkerClient($sockets[0], $roster, $server);
        $worker = new ReadyCirclePhotoConnectedClient($sockets[1]);
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerProtectedMode($switch);
        try {
            $manager->sendEnable($initiator, $worker, $attemptId, $onOutcome);
            $worker->write();
            $master->read();
            self::assertFalse($master->hasPendingWrite());
            $outcome = Hilos::$sr->getNextQueuedSignal();
            self::assertInstanceOf(ProtectedModeWorkerDispatch::class, $outcome);
            $permitted = $revokeBeforeDispatch !== true;
            $outcome->send();
            self::assertTrue($master->hasPendingWrite());
            $permitted = $revokeBeforeDispatch === null;
            $master->write();
            $worker->read();
            $frame = $worker->getNextMessage();
            self::assertInstanceOf(ProtectedModeRequestOutcomeDTO::class, $frame);
            self::assertSame($permitted ? DeliveryOutcome::Done : DeliveryOutcome::Unknown, $frame->result->outcome);
            self::assertSame($permitted ? self::FREEZE_ID : null, $frame->result->freezeId);
            self::assertSame($initiator->getId(), $frame->agentId);
            self::assertSame(1, $frame->requestId);
            self::assertNull($worker->getNextMessage());
            $manager->handleDaemonMessage($frame);
        } finally {
            $worker->close();
            $master->close();
            Hilos::$cluster = $previousCluster;
        }
    }

    /**
     * Names one member of the circle, proves the address, and opens a tab for them.
     *
     * @throws HilosException When a seed insert fails
     */
    private function seedMemberOnline(): void
    {
        self::seedCircle(self::EMAIL_TYPE, self::MEMBER_EMAIL);
        self::seedIdentity(self::MEMBER_USER_ID, self::EMAIL_TYPE, self::MEMBER_EMAIL);
        self::seedSession(self::TOKEN, self::MEMBER_USER_ID, self::CREATED_AT, self::EXPIRES_AT);
        /** @var ReadyCirclePhotoRtContext $rt */
        $rt = Hilos::$rt;
        $rt->connections()->add(ReadyCirclePhotoConnection::create('accept-1', self::MEMBER_USER_ID, self::TOKEN));
    }

    /**
     * Reads back one of the initiator's log streams, which the case expects to have been written.
     *
     * @param AgentInterface $initiator Agent whose stream is read
     * @param bool $errorStream Whether to read the error twin rather than the main stream
     * @return string Stream contents
     */
    private function agentLog(AgentInterface $initiator, bool $errorStream): string
    {
        $path = AgentLogStream::pathFor($this->logDirectory, $initiator->getId(), $errorStream);
        $this->assertFileExists($path, 'The initiator\'s stream was never written');

        return (string)file_get_contents($path);
    }

    /**
     * Inserts one named member of the circle, the way the admin surface would have.
     *
     * @param string $type Identity type of the named pair
     * @param string $identifier Normalized identifier of the named pair
     * @throws HilosException When the insert fails
     */
    private static function seedCircle(string $type, string $identifier): void
    {
        Database::sqlRun(
            'INSERT INTO `hilos_verifier_circle` (`identity_type`, `identifier`, `created_at`) VALUES (?, ?, ?)',
            [$type, $identifier, TimeHelper::nowMs()],
        );
    }

    /**
     * Runs one direction of the circle table's stub file.
     *
     * @param bool $down Run the down (drop) stub when true, the create stub when false
     * @throws HilosException When the stub statement fails
     */
    private static function runCircleStub(bool $down): void
    {
        // external-boundary: the neutral element of the name being built - the up file carries no suffix
        $suffix = $down ? '_down' : '';
        $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_hilos_verifier_circle{$suffix}.sql";
        Database::sqlRun((string)file_get_contents($stub));
    }

    /**
     * Drains and returns all queued signals from the signal router.
     *
     * @return list<SignalDTO> Drained signals in queue order
     */
    private static function drainQueuedSignals(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }

        return $signals;
    }

    /**
     * @param list<SignalDTO> $signals Drained signals
     * @return list<string> Their signal types, in queue order
     */
    private static function typesOf(array $signals): array
    {
        return array_map(static fn(SignalDTO $signal): string => $signal->signalType->getType(), $signals);
    }
}

/**
 * Worker manager hosting the one test initiator; nothing it does here needs the daemon link.
 */
final class ReadyCirclePhotoTestManager extends WorkerManager
{
    public function __construct()
    {
        parent::__construct(1);
    }

    /**
     * Puts the test initiator on this worker, the way a daemon start message would.
     *
     * @param string $agentIndex Index to host the initiator under
     * @return ReadyCirclePhotoTestAgent The hosted agent
     * @throws AgentCreationFailedException If the agent cannot be created
     */
    public function hostAgent(string $agentIndex): ReadyCirclePhotoTestAgent
    {
        $agent = $this->agentManager->createAndAddAgent(ReadyCirclePhotoTestAgent::AGENT_TYPE, $agentIndex);

        return $agent instanceof ReadyCirclePhotoTestAgent
            ? $agent
            : throw new RuntimeException('The test agent manager handed out a foreign agent.');
    }

    public function useDaemonConnection(WorkerDaemonClient $worker): void
    {
        $this->daemonClient = $worker;
    }

    public function replaceAgent(ReadyCirclePhotoTestAgent $old): ReadyCirclePhotoTestAgent
    {
        $this->agentManager->removeAgent($old->getId());
        return $this->hostAgent($old->getIndex());
    }

    public function answerEnable(ReadyCirclePhotoTestAgent $initiator, string $freezeId): void
    {
        $this->reply($initiator->getId(), $this->dispatchEnable($initiator), $freezeId);
    }

    public function dispatchEnable(ReadyCirclePhotoTestAgent $initiator, string $attemptId = ReadyCirclePhotoTestAgent::ATTEMPT_ID): int
    {
        $client = new ReadyCirclePhotoWorkerClient();
        $this->sendEnable($initiator, $client, $attemptId);
        return $client->request->requestId;
    }

    public function sendEnable(
        ReadyCirclePhotoTestAgent $initiator,
        WorkerDaemonClient $client,
        string $attemptId = ReadyCirclePhotoTestAgent::ATTEMPT_ID,
        ?Closure $onOutcome = null,
    ): void {
        $initiator->enable($attemptId, $onOutcome);
        $this->dispatchQueuedRequests($client);
    }

    public function dispatchQueuedRequests(WorkerDaemonClient $client): void
    {
        $this->daemonClient = $client;
        new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($this);
    }

    public function reply(string $agentId, int $requestId, string $freezeId): void
    {
        $this->handleDaemonMessage(WorkerDTO::factoryWorkerDTO(new ProtectedModeRequestOutcomeDTO(
            $agentId,
            $requestId,
            new ProtectedModeRequestOutcome(DeliveryOutcome::Done, freezeId: $freezeId),
        )->toJson()));
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        return new ReadyCirclePhotoTestAgentManager();
    }
}

/** Adopts the test's worker endpoint as an already established IPC socket. */
final class ReadyCirclePhotoConnectedClient extends WorkerDaemonClient
{
    public function __construct(Socket $socket)
    {
        $this->socket = $socket;
        $this->state = DaemonConnectionState::CONNECTED;
    }
}

final class ReadyCirclePhotoMasterClient extends WorkerClient
{
    public ?int $now = null;

    protected function protectedModeWindowNowMs(): int
    {
        return $this->now ?? parent::protectedModeWindowNowMs();
    }
}

/** Captures the numbered request without opening a second daemon for the photograph fixture. */
final class ReadyCirclePhotoWorkerClient extends WorkerDaemonClient
{
    public WorkerProtectedModeRequestDTO $request;

    public function isConnected(): bool
    {
        return true;
    }

    public function sendProtectedModeRequest(WorkerProtectedModeRequestDTO $request): void
    {
        $this->request = $request;
    }
}

/**
 * Agent manager building the test initiator under the index it is asked for.
 */
final class ReadyCirclePhotoTestAgentManager extends AgentManager
{
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new ReadyCirclePhotoTestAgent($agentIndex);
    }
}

/**
 * An initiator that knows nothing about the circle: its ready hook only answers, as a test drive
 * answers its enter.
 */
final class ReadyCirclePhotoTestAgent extends AbstractAgent
{
    /** @var string Agent type identifier */
    public const string AGENT_TYPE = 'unit_ready_circle_photo';

    /** How many times the ready hook ran */
    public const string ATTEMPT_ID = 'photo-attempt';

    public int $readyCalls = 0;

    /** Queue a progress request synchronously from the hook when the test asks for it. */
    public bool $reportProgressWhenReady = false;

    /**
     * @param ?string $agentIndex Index this agent is hosted under
     */
    public function __construct(?string $agentIndex)
    {
        $this->agentIndex = $agentIndex;
    }

    public function enable(string $attemptId, ?Closure $onOutcome = null): void
    {
        $this->requestProtectedModeEnable('restore', 'accept-1', null, freezeAttemptId: $attemptId, onOutcome: $onOutcome);
    }

    public function onStop(): void
    {
    }

    /**
     * Counts the call and queues an answer, so what the hook queues is seen to follow the circle.
     *
     * @throws InvalidArgumentException When the answer cannot be named
     */
    public function onProtectedModeReady(): void
    {
        $this->readyCalls++;
        if ($this->reportProgressWhenReady) {
            $this->markProgress();
        }
        $this->replyToCommand(CommandReplyDTO::ok('corr-ready-circle-photo'));
    }

    /** @throws InvalidArgumentException When the progress signal cannot be named */
    public function markProgress(): void
    {
        $this->reportProtectedModeProgress();
    }
}

/**
 * The smallest concrete connection row: the framework session triple and nothing else.
 */
final class ReadyCirclePhotoConnection extends HilosSessionConnection
{
    /**
     * @return string Runtime collection key
     */
    public static function getRtCollectionKey(): string
    {
        return ReadyCirclePhotoRtContext::connections;
    }

    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row (nothing of its own to read)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Partial update (nothing of its own to apply)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/**
 * A project connections collection, as every project that has sessions declares one.
 *
 * @extends HilosSessionConnections<ReadyCirclePhotoConnection>
 */
final class ReadyCirclePhotoConnections extends HilosSessionConnections
{
    public const string STATE_CLASS = ReadyCirclePhotoConnection::class;
}

/**
 * A runtime context whose connections extend the framework base, as demo/chat does.
 */
final class ReadyCirclePhotoRtContext extends RtContext
{
    public const string connections = 'connections';

    /**
     * Mounts the one collection these cases need: the project's live connections.
     */
    public function configure(): void
    {
        $this->_stateCollections[self::connections] = ReadyCirclePhotoConnections::init();
    }

    /**
     * @return ReadyCirclePhotoConnections Live connections of this context
     */
    public function connections(): ReadyCirclePhotoConnections
    {
        /** @var ReadyCirclePhotoConnections $connections */
        $connections = $this->_stateCollections[self::connections];

        return $connections;
    }
}
