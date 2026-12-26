<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\PendingLeadership;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\AgentLossSink;
use Hilos\Core\Agent\DTO\AgentMessageDTOInterface;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Hilos;
use Hilos\ProtectedMode\ProtectedModeAgentStopSink;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;

/**
 * An agent that went down with its worker leaves the master's roster too.
 *
 * Two rules of the agent lifecycle are one bargain: an agent lives until its worker does, and
 * addressing an agent that is not there starts it. A worker that dies without reporting breaks
 * the second half through the first - no stop report arrives, so the roster goes on naming its
 * agents and the master takes them for alive, declining the very start that would bring one
 * back. The agent nothing ever stops on purpose is the one this strands for good: the mail pool
 * the freeze deliberately spares is never reported stopped, so its record is never cleared, and
 * the node sends no mail until the daemon restarts.
 */
final class WorkerDeathForgetsItsAgentsTest extends TestCase
{
    private const string AGENT_TYPE = 'worker_death_agent';

    /** Index of the worker these tests kill. */
    private const int HOST_WORKER = 3;

    /** Node the worker ran on, in the case about the cluster's placement. */
    private const string THIS_NODE = 'node-a';

    /** Node that placed the agent on it, and is told of the stop. */
    private const string LEADER_NODE = 'node-b';

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, WorkerDeathTestHilos::class);
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);

        parent::tearDown();
    }

    public function testAgentsOfADeadWorkerLeaveTheRoster(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), new WorkerDeathTestAgentDaemon('2'), self::HOST_WORKER, false);

        $lost = $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame([$this->agentId('1'), $this->agentId('2')], $lost);
        $this->assertFalse($manager->hasAgent($this->agentId('1')));
        $this->assertFalse($manager->hasAgent($this->agentId('2')));
    }

    /**
     * The master read a write from the worker before it died, and the dispatch has not answered it yet: the roster
     * lets the worker's agent go at once, and the cluster's placement hears of its stop only once the write is
     * answered. The leader places the agent anew on that word, so the word must not go ahead of the old instance's
     * last write.
     */
    public function testTheRosterLetsADeadWorkersAgentGoAtOnceAndThePlacementHearsBehindAnUnansweredWrite(): void
    {
        $previousRouter = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        $mesh = new WorkerDeathTestPlacementMesh();
        $placement = new ClusterPlacement(self::THIS_NODE, $mesh, new WorkerDeathTestPlacementExecutor());
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $order = new PlacementId(self::LEADER_NODE, 0, 1);
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);

        try {
            $initialFrames = $this->placeForTheLeader($placement, $topics, $order);
            $write = $this->readAWriteFromTheWorker($manager);

            $lost = $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

            $this->assertSame([$this->agentId('1')], $lost);
            $this->assertFalse($manager->hasAgent($this->agentId('1')), 'The roster lets the agent go at once');
            $this->assertSame($initialFrames, $topics->frames(self::LEADER_NODE),
                'The leader hears nothing while the write read from the worker is unanswered');
            $this->assertSame([], $mesh->sent, 'No direct placement frame was sent before the write was answered');

            RtSyncStreamSettle::settle($write, true);
        } finally {
            Hilos::$sr = $previousRouter;
            Hilos::$cluster = $previousCluster;
        }

        $this->assertTheRemovalAloneFollowed(
            $initialFrames, $topics, $order, 'The leader is told of the stop exactly once after the write is answered',
        );
        $this->assertSame([], $mesh->sent, 'The worker loss sends no direct placement frames');
    }

    /**
     * The dispatch has answered the dead worker's write on this node and the live peers have not: the cluster's placement
     * says nothing of the agent's stop until they do. An agent lost with its worker leaves the node's published roster by
     * the same rule as a stopped one: the leader places the agent anew on that word, so every live peer answers the old
     * instance's writes before the word leaves.
     */
    public function testThePlacementHearsOfADeadWorkersAgentOnlyOnceThePeersHaveAnsweredItsWrite(): void
    {
        $previousRouter = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        $mesh = new WorkerDeathTestPlacementMesh();
        $mesh->holdRtWritesAnswered = true;
        $placement = new ClusterPlacement(self::THIS_NODE, $mesh, new WorkerDeathTestPlacementExecutor());
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $order = new PlacementId(self::LEADER_NODE, 0, 1);
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);

        try {
            $initialFrames = $this->placeForTheLeader($placement, $topics, $order);
            $write = $this->readAWriteFromTheWorker($manager);

            $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);
            RtSyncStreamSettle::settle($write, true);

            $this->assertSame($initialFrames, $topics->frames(self::LEADER_NODE),
                'The leader hears nothing while the peers have not answered the write');
            $this->assertSame([], $mesh->sent, 'No direct placement frame was sent before the peers answered');
            $this->assertCount(1, $mesh->heldRtWritesAnswered, 'The stop of the lost agent is what waits for the peers');

            $mesh->releaseRtWritesAnswered();
        } finally {
            Hilos::$sr = $previousRouter;
            Hilos::$cluster = $previousCluster;
        }

        $this->assertTheRemovalAloneFollowed(
            $initialFrames, $topics, $order, 'The leader is told of the stop exactly once after the peers answered',
        );
        $this->assertSame([], $mesh->sent, 'The worker loss sends no direct placement frames');
    }

    public function testAnAgentOnAnotherWorkerIsUntouched(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), new WorkerDeathTestAgentDaemon('2'), self::HOST_WORKER + 1, false);

        $lost = $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame([$this->agentId('1')], $lost);
        $this->assertTrue($manager->hasAgent($this->agentId('2')));
    }

    public function testARegularAndAMonopolisticWorkerOfTheSameIndexAreToldApart(): void
    {
        // The roster keys a host by a signed id - monopolistic workers count down from zero - so
        // the two hosts numbered three are different hosts, and killing one must not touch the
        // other.
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), new WorkerDeathTestAgentDaemon('2'), self::HOST_WORKER, true);

        $lost = $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame([$this->agentId('1')], $lost);
        $this->assertTrue($manager->hasAgent($this->agentId('2')));
    }

    public function testTheDaemonSideStopHookRunsForEachLostAgent(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $first = new WorkerDeathTestAgentDaemon('1');
        $second = new WorkerDeathTestAgentDaemon('2');
        $manager->addAgent($this->agentId('1'), $first, self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), $second, self::HOST_WORKER, false);

        $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertTrue($first->stopped);
        $this->assertTrue($second->stopped);
    }

    public function testAFailingStopHookDoesNotStrandTheRestOfTheRoster(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $survivor = new WorkerDeathTestAgentDaemon('2');
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestThrowingAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), $survivor, self::HOST_WORKER, false);

        $lost = $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame([$this->agentId('1'), $this->agentId('2')], $lost);
        $this->assertFalse($manager->hasAgent($this->agentId('1')));
        $this->assertFalse($manager->hasAgent($this->agentId('2')));
        $this->assertTrue($survivor->stopped, 'The agent after the failing hook still has to be stopped.');
    }

    public function testTheLossSinkIsToldOnceWithEveryAgentTheWorkerHosted(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $sink = new WorkerDeathTestLossSink();
        $manager->registerAgentLossSink($sink);
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), new WorkerDeathTestAgentDaemon('2'), self::HOST_WORKER, false);

        $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame(
            [[self::HOST_WORKER, false, [$this->agentId('1'), $this->agentId('2')]]],
            $sink->reports,
            'One report for the worker, naming every agent it hosted - not one report per agent.',
        );
    }

    public function testTheLossSinkHearsNothingWhenTheWorkerHostedNoAgents(): void
    {
        // Workers come and go without carrying anything, and a project told about each of those
        // would learn to ignore the report that matters.
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $sink = new WorkerDeathTestLossSink();
        $manager->registerAgentLossSink($sink);
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER + 1, false);

        $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame([], $sink->reports);
    }

    public function testReportedStopsLeaveNoAgentsForTheLossSink(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $sink = new WorkerDeathTestLossSink();
        $manager->registerAgentLossSink($sink);
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), new WorkerDeathTestAgentDaemon('2'), self::HOST_WORKER, false);

        $manager->handleAgentStopped(new WorkerAgentStoppedDTO($this->agentId('1')));
        $manager->handleAgentStopped(new WorkerAgentStoppedDTO($this->agentId('2')));
        $lost = $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame([], $lost);
        $this->assertSame([], $sink->reports);
    }

    public function testOnlyUnreportedAgentReachesTheLossSink(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $sink = new WorkerDeathTestLossSink();
        $manager->registerAgentLossSink($sink);
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), new WorkerDeathTestAgentDaemon('2'), self::HOST_WORKER, false);

        $manager->handleAgentStopped(new WorkerAgentStoppedDTO($this->agentId('1')));
        $lost = $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertSame([$this->agentId('2')], $lost);
        $this->assertSame([[self::HOST_WORKER, false, [$this->agentId('2')]]], $sink->reports);
    }

    public function testTheLossSinkIsToldAfterTheRosterIsAlreadyEmpty(): void
    {
        // The order the stop sink keeps too: a reader that looks at the roster has to find the
        // agents gone, or it would answer about something the master no longer has.
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $sink = new WorkerDeathTestLossSink($manager, $this->agentId('1'));
        $manager->registerAgentLossSink($sink);
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);

        $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);

        $this->assertFalse($sink->rosterStillNamedIt);
    }

    public function testAFailingCleanupStepStillForgetsEveryAgentAndRaisesTheFirstFailure(): void
    {
        // A framework step that fails for one agent must not leave the next one recorded on the
        // dead worker, nor keep the loss report from being made: the failure leaves only after.
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $refusal = new RuntimeException('The stop sink refused the first agent.');
        $stopSink = new WorkerDeathTestRefusingStopSink($this->agentId('1'), $refusal);
        $lossSink = new WorkerDeathTestLossSink();
        $manager->registerAgentStopSink($stopSink);
        $manager->registerAgentLossSink($lossSink);
        $manager->addAgent($this->agentId('1'), new WorkerDeathTestAgentDaemon('1'), self::HOST_WORKER, false);
        $manager->addAgent($this->agentId('2'), new WorkerDeathTestAgentDaemon('2'), self::HOST_WORKER, false);

        $raised = null;
        try {
            $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);
        } catch (Throwable $e) {
            $raised = $e;
        }

        $this->assertSame($refusal, $raised, 'The first cleanup failure is the one that leaves.');
        $this->assertFalse($manager->hasAgent($this->agentId('1')));
        $this->assertFalse($manager->hasAgent($this->agentId('2')), 'The agent after the failing step still leaves the roster.');
        $this->assertSame([$this->agentId('1'), $this->agentId('2')], $stopSink->heard);
        $this->assertSame(
            [[self::HOST_WORKER, false, [$this->agentId('1'), $this->agentId('2')]]],
            $lossSink->reports,
            'The loss is still reported once, naming every agent the worker hosted.',
        );
    }

    public function testARosterThatStillNamesTheAgentRefusesToStartItAgain(): void
    {
        // The defect itself, held so the assertion below means something: while the record
        // stands and claims a worker client, the frame that would revive the agent finds it
        // already there and starts nothing.
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $server = $this->buildServer($manager);

        $this->sendFrame($server);
        $this->sendFrame($server);

        $this->assertSame([$this->agentId('1')], $server->startedAgentIds);
    }

    public function testAnAgentLostWithItsWorkerIsStartedAgainByTheNextFrame(): void
    {
        $manager = new WorkerDeathTestAgentManagerDaemon();
        $server = $this->buildServer($manager);

        $this->sendFrame($server);
        $manager->forgetAgentsOfWorker(self::HOST_WORKER, false);
        $this->sendFrame($server);

        $this->assertSame(
            [$this->agentId('1'), $this->agentId('1')],
            $server->startedAgentIds,
            'Once the roster forgets the dead worker, addressing the agent has to start it again.',
        );
    }

    /**
     * Places instance 1 of the agent on this node by the leader's order and subscribes the leader to this node's topics.
     * Binds {@see Hilos::$cluster}, which the caller restores.
     *
     * @param ClusterPlacement $placement Placement of this node
     * @param PlacementTopicsFixture $topics Topic frames that placement publishes
     * @param PlacementId $order Order the leader places the agent by
     * @return list<PeerDTO> What the leader got on subscribing, its picture of hosted agents holding that order alone
     */
    private function placeForTheLeader(ClusterPlacement $placement, PlacementTopicsFixture $topics, PlacementId $order): array
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership(new PendingLeadership());
        Hilos::$cluster->registerPlacement($placement);
        PlaceRequestFixture::receive($placement, self::LEADER_NODE, new PeerPlaceAgentDTO(self::AGENT_TYPE, '1', $order));
        $frames = $topics->subscribe(self::LEADER_NODE);
        $this->assertCount(2, $frames);
        $this->assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        $this->assertSame(PeerTopicName::HostedAgents, $frames[0]->topic);
        $this->assertInstanceOf(HostedAgentsPicture::class, $frames[0]->picture);
        $this->assertCount(1, $frames[0]->picture->agents);
        $this->assertTrue(new HostedAgentRemoval(self::AGENT_TYPE, '1', $order)->matches($frames[0]->picture->agents[0]));

        return $frames;
    }

    /**
     * Has the master read one RT write of a worker and leaves it unanswered. Binds {@see Hilos::$sr}, which the caller
     * restores.
     *
     * @param WorkerDeathTestAgentManagerDaemon $manager Master that reads the write
     * @return RtSyncSignalDataInterface The write as the master queued it, for the caller to answer
     */
    private function readAWriteFromTheWorker(WorkerDeathTestAgentManagerDaemon $manager): RtSyncSignalDataInterface
    {
        Hilos::$sr = new SignalRouter();
        $manager->handleWorkerRtSyncStream(
            RtSyncStreamOperation::fromSignalData(new RtSyncCreatedSignalData('workerDeathRows', '1', ['name' => 'Ada']), 1),
            static function (bool $applied): void {
            },
        );
        $write = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(RtSyncSignalDataInterface::class, $write);

        return $write;
    }

    /**
     * Asserts the leader got one frame since subscribing: the removal of the order's instance from the hosted agents.
     *
     * @param list<PeerDTO> $initialFrames What the leader got on subscribing
     * @param PlacementTopicsFixture $topics Topic frames of the placement
     * @param PlacementId $order Order whose removal is owed
     * @param string $miscounted What a number of later frames other than one would mean
     */
    private function assertTheRemovalAloneFollowed(
        array $initialFrames, PlacementTopicsFixture $topics, PlacementId $order, string $miscounted,
    ): void {
        $changes = array_slice($topics->frames(self::LEADER_NODE), count($initialFrames));
        $this->assertCount(1, $changes, $miscounted);
        $this->assertInstanceOf(PeerTopicChangeDTO::class, $changes[0]);
        $this->assertSame(PeerTopicName::HostedAgents, $changes[0]->topic);
        $this->assertEquals(new HostedAgentsChange(new HostedAgentRemoval(self::AGENT_TYPE, '1', $order)), $changes[0]->change);
    }

    /**
     * @param string $index Agent index
     * @return string Composed agent id
     */
    private function agentId(string $index): string
    {
        return self::AGENT_TYPE . ':' . $index;
    }

    /**
     * Delivers one frame addressed to the instance agent.
     *
     * @param WorkerDeathTestWorkerServer $server Server under test
     */
    private function sendFrame(WorkerDeathTestWorkerServer $server): void
    {
        try {
            $server->sendSignalToAgent(self::AGENT_TYPE, '1', new DaemonAgentMessageDTO(
                $this->agentId('1'),
                new SignalDTO(
                    new SignalSource(SignalSource::DAEMON),
                    new SignalType('noop'),
                    new SignalName('noop'),
                    new SignalData([]),
                ),
            ));
        } catch (Throwable) {
            // Expected: what this test reads is whether the frame reached a start, and no worker
            // process is registered here for the frame itself to travel down afterwards.
        }
    }

    /**
     * @param WorkerDeathTestAgentManagerDaemon $manager Agent manager the server routes starts through
     * @return WorkerDeathTestWorkerServer Server holding that manager
     */
    private function buildServer(WorkerDeathTestAgentManagerDaemon $manager): WorkerDeathTestWorkerServer
    {
        // Skip the constructor: it reads worker env and creates a log directory this test does
        // not exercise. Only the agent manager is needed.
        $server = new ReflectionClass(WorkerDeathTestWorkerServer::class)->newInstanceWithoutConstructor();

        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($server, $manager);
        $server->managerDouble = $manager;

        return $server;
    }
}

/**
 * Worker server that records every start and stops short of picking a worker.
 *
 * Starts land on {@see WorkerDeathForgetsItsAgentsTest::HOST_WORKER} so the test can kill the
 * host the agent was placed on.
 */
final class WorkerDeathTestWorkerServer extends WorkerServer
{
    /** @var list<string> Agent ids this server was asked to start, in order */
    public array $startedAgentIds = [];

    /** The same manager the base class holds privately, so the start below can reach it. */
    public WorkerDeathTestAgentManagerDaemon $managerDouble;

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    protected function startAgent(string $agentType, ?string $agentIndex = null, ?AgentStartSink $immediateStartSink = null): void
    {
        $agentId = $this->buildAgentId($agentType, $agentIndex);
        $this->startedAgentIds[] = $agentId;
        $this->managerDouble->addAgent(
            $agentId,
            $this->managerDouble->instantiateAgentDaemon($agentType, $agentIndex),
            3,
            false,
        );
    }

    protected function onStart(): void
    {
        // Not used in this test
    }
}

/**
 * Agent manager whose factory answers the one type this test declares.
 */
final class WorkerDeathTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type that was asked for
     * @param ?string $agentIndex Agent index that was asked for
     * @return AgentDaemonInterface Daemon that reports itself linked, the way a live one does
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return new WorkerDeathTestBoundAgentDaemon($agentIndex);
    }
}

/**
 * Agent daemon that records the stop it was given.
 */
class WorkerDeathTestAgentDaemon extends TopologyTestAgentDaemon
{
    /** True once the daemon-side stop hook has run. */
    public bool $stopped = false;

    public function __construct(?string $agentIndex)
    {
        $this->agentIndex = $agentIndex;
    }

    public function onStop(): void
    {
        $this->stopped = true;
    }

    /**
     * @param AgentMessageDTOInterface $message Message that would go to a user; unused here
     */
    public function sendToUser(AgentMessageDTOInterface $message): void
    {
        // Not used in this test
    }
}

/**
 * Agent daemon that answers a frame the way a linked one does.
 *
 * Standing in for the state the defect leaves behind: the record names a worker client, so the
 * master reads the agent as live and routes the frame instead of starting it.
 */
final class WorkerDeathTestBoundAgentDaemon extends WorkerDeathTestAgentDaemon
{
    public function hasWorkerClient(): bool
    {
        return true;
    }
}

/**
 * Loss sink that records what it was told, and when.
 */
final class WorkerDeathTestLossSink implements AgentLossSink
{
    /** @var list<array{0: int, 1: bool, 2: list<string>}> Every report, in order */
    public array $reports = [];

    /** Whether the roster still named the watched agent at the moment of the report. */
    public bool $rosterStillNamedIt = false;

    /**
     * @param ?WorkerDeathTestAgentManagerDaemon $manager Roster to read back, when the test asks
     * @param ?string $watchedAgentId Agent to look for in it
     */
    public function __construct(
        private readonly ?WorkerDeathTestAgentManagerDaemon $manager = null,
        private readonly ?string $watchedAgentId = null,
    ) {
    }

    /**
     * @param int $workerIndex Index of the worker that died
     * @param bool $isMonopolistic True when that worker was monopolistic
     * @param list<string> $agentIds Ids of the agents it was hosting
     */
    public function reportAgentsLostWithWorker(int $workerIndex, bool $isMonopolistic, array $agentIds): void
    {
        $this->reports[] = [$workerIndex, $isMonopolistic, $agentIds];

        if ($this->manager !== null && $this->watchedAgentId !== null) {
            $this->rosterStillNamedIt = $this->manager->hasAgent($this->watchedAgentId);
        }
    }
}

/**
 * Stop sink that hears every stop and refuses one of them.
 */
final class WorkerDeathTestRefusingStopSink implements ProtectedModeAgentStopSink
{
    /** @var list<string> Every agent id the sink was told about, in order */
    public array $heard = [];

    /**
     * @param string $refusedAgentId Agent whose stop the sink fails on
     * @param RuntimeException $refusal Failure raised for that agent, kept by the test to compare
     */
    public function __construct(
        private readonly string $refusedAgentId,
        private readonly RuntimeException $refusal,
    ) {
    }

    /**
     * @param string $agentId Id of the agent that stopped
     */
    public function onAgentStopped(string $agentId): void
    {
        $this->heard[] = $agentId;

        if ($agentId === $this->refusedAgentId) {
            throw $this->refusal;
        }
    }
}

/** Placement mesh whose peers have answered every announced RT write, unless a test holds their answers back. */
final class WorkerDeathTestPlacementMesh implements PlacementMesh
{
    /** @var list<array{string, PeerDTO}> Direct frames in send order */
    public array $sent = [];

    /** Whether a wait for RT answers is held until {@see self::releaseRtWritesAnswered()} instead of ending at once */
    public bool $holdRtWritesAnswered = false;

    /** @var list<Closure(): void> Waits for RT answers held so far, in the order asked */
    public array $heldRtWritesAnswered = [];

    public function request(
        string $nodeId, PeerDTO $frame, Closure $onOutcome, ?Closure $mayAdmit = null, ?Closure $positionAssigned = null,
    ): void {
        if (($mayAdmit === null || $mayAdmit()) && $this->sendToNode($nodeId, $frame)) {
            $positionAssigned?->__invoke();
        }
    }

    public function sendToNode(string $nodeId, PeerDTO $frame): bool
    {
        $this->sent[] = [$nodeId, $frame];
        return true;
    }

    public function broadcastToNodes(PeerDTO $frame): void
    {
        // Not used in this test
    }

    public function nodeCapabilities(string $nodeId): ?array
    {
        return ['slots=10'];
    }

    public function nodePlacementReading(string $nodeId): NodePlacementReading
    {
        return NodePlacementReading::Open;
    }

    public function onlineNodeIds(): array
    {
        return ['node-a', 'node-b'];
    }

    public function afterRtWritesAnswered(Closure $then): void
    {
        if (!$this->holdRtWritesAnswered) {
            $then();

            return;
        }
        $this->heldRtWritesAnswered[] = $then;
    }

    /** Ends the waits for RT answers held so far, in the order asked; a wait asked meanwhile stays held */
    public function releaseRtWritesAnswered(): void
    {
        $held = $this->heldRtWritesAnswered;
        $this->heldRtWritesAnswered = [];
        foreach ($held as $then) {
            $then();
        }
    }
}

/**
 * Placement executor that seats every agent on the worker these tests kill.
 */
final class WorkerDeathTestPlacementExecutor implements PlacementExecutor
{
    public function requiredCapabilities(string $agentType, ?string $agentIndex): array
    {
        return [];
    }

    public function placementProfile(string $agentType, ?string $agentIndex): ResourceProfile
    {
        return ResourceProfile::none();
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     * @return ?int Fixture placement result
     */
    public function executePlacement(string $agentType, ?string $agentIndex, ?AgentStartSink $immediateStartSink = null): ?int
    {
        return 3;
    }

    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        return 3;
    }

    public function busyUntilMs(string $agentType, ?string $agentIndex): ?int
    {
        return null;
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?Closure $stopped Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     */
    public function revokePlacement(
        string $agentType,
        ?string $agentIndex,
        ?Closure $stopped = null,
        ?AgentStartSink $immediateStartSink = null,
    ): void
    {
        $stopped?->__invoke();
    }
}

/**
 * Agent daemon whose stop hook fails, to prove the rest of the roster still leaves.
 */
final class WorkerDeathTestThrowingAgentDaemon extends WorkerDeathTestAgentDaemon
{
    public function onStop(): void
    {
        throw new RuntimeException('stop hook refused');
    }
}

/**
 * Project facade whose registry declares the one instance agent these tests address.
 *
 * Abstract because only its registry constant is read.
 */
abstract class WorkerDeathTestHilos extends Hilos
{
    public const array AGENTS = [
        'worker_death_agent' => [
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}
