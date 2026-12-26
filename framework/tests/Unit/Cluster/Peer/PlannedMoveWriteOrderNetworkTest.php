<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\MoveEnd;
use Hilos\Cluster\Placement\MoveOutcome;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Tests\Unit\Cluster\Placement\MoveRuleTestHilos;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestRtContext;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestState;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestWorkerServer;
use Hilos\Tests\Unit\ReaderNativeAgents;
use Hilos\TruthSource\RtReplicaConfirmation;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The last writes of an agent under a planned move, as a third node sees them (HIL-2779).
 *
 * The leader moves the agent from the source to the target, and the reader hosts neither copy but
 * keeps the row both of them write. The stop barrier, the peer servers, their RT streams and the
 * masters that send and apply the row are the real ones. A worker is not: the copy of the agent is
 * the executor's hook, which hands its writes to the master the way the link of a worker does.
 */
final class PlannedMoveWriteOrderNetworkTest extends TestCase
{
    private const string LEADER = 'leader';
    private const string SOURCE = 'source';
    private const string TARGET = 'target';
    private const string READER = 'reader';
    private const string AGENT = 'plain';
    private const string ROW = 'progress';
    private const string COLLECTION = DaemonManagerRtSyncPeerTestRtContext::ROWS;

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    private ScriptedPeerNetwork $network;

    /** @var array<string, ClusterPlacement> Placement of each node */
    private array $placements = [];

    /** @var array<string, NativePlacementExecutor> Worker side of each node, whose hooks are the agent */
    private array $executors = [];

    /** @var array<string, PlannedMoveWriteOrderMaster> Master of each node */
    private array $masters = [];

    private ScriptedPeerPipe $sourceToLeader;

    private ScriptedPeerPipe $targetToLeader;

    private ScriptedPeerPipe $sourceToReader;

    /** @var list<MoveEnd> Ends told to the caller of the move */
    private array $ends = [];

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, MoveRuleTestHilos::class);
        $this->network = new ScriptedPeerNetwork();
        // The source has the most room, so the agent starts there; the target is the only other node with any.
        $this->node(self::LEADER, NodeRole::Master);
        $this->node(self::SOURCE, NodeRole::Slave, ['slots=100']);
        $this->node(self::TARGET, NodeRole::Slave, ['slots=10']);
        $this->node(self::READER, NodeRole::Slave);
        $this->lead();
        foreach ([self::LEADER, self::SOURCE, self::TARGET, self::READER] as $nodeId) {
            $this->master($nodeId);
        }
        $this->agentOnTheSource();
    }

    protected function tearDown(): void
    {
        try {
            $this->network->close();
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);
        }
    }

    /** The source has stopped its copy at once, but the last write is still on the way to the reader. */
    public function testTheSourceAnswersTheStopOnlyOnceTheReaderAnsweredItsLastWrite(): void
    {
        $this->runningOnTheSource();
        $this->sourceToReader->hold(self::SOURCE);

        $this->move();

        $stops = $this->delivered($this->sourceToLeader, self::LEADER, PeerStopAgentDTO::class);
        self::assertCount(1, $stops);
        self::assertTrue($stops[0]->planned);
        self::assertSame([[self::AGENT, null]], $this->executors[self::SOURCE]->revoked);
        self::assertSame([[self::SOURCE, 'first']], $this->masters[self::READER]->applied);
        self::assertSame([], $this->confirmedStops());

        $this->sourceToReader->release(self::SOURCE);
        $this->network->run();

        self::assertSame([[self::SOURCE, 'first'], [self::SOURCE, 'last']], $this->masters[self::READER]->applied);
        self::assertCount(1, $this->confirmedStops());
    }

    /**
     * The source is stopped at once, but its last write is still on the way to the reader.
     *
     * Red without the wait for the peers' answers ahead of the hosted removal in
     * {@see ClusterPlacement::trackLocalStop()}: the leader reads the removal as the stop and orders the target.
     */
    public function testTheStopIsConfirmedOnlyOnceTheReaderAnsweredTheLastWrite(): void
    {
        $this->agentOnTheTarget();
        $this->runningOnTheSource();
        $this->sourceToReader->hold(self::SOURCE);

        $this->move();

        self::assertCount(1, $this->delivered($this->sourceToLeader, self::LEADER, PeerStopAgentDTO::class));
        self::assertTrue($this->delivered($this->sourceToLeader, self::LEADER, PeerStopAgentDTO::class)[0]->planned);
        self::assertSame([[self::AGENT, null]], $this->executors[self::SOURCE]->revoked, 'The source has stopped its copy');
        self::assertSame([[self::SOURCE, 'first']], $this->masters[self::READER]->applied);
        self::assertSame([], $this->confirmedStops());
        self::assertSame([], $this->delivered($this->targetToLeader, self::LEADER, PeerPlaceAgentDTO::class));
        self::assertSame([], $this->executors[self::TARGET]->executed);

        $this->sourceToReader->release(self::SOURCE);
        $this->network->run();

        self::assertSame([self::SOURCE, 'last'], $this->masters[self::READER]->applied[1]);
        self::assertCount(1, $this->confirmedStops());
        self::assertCount(1, $this->delivered($this->targetToLeader, self::LEADER, PeerPlaceAgentDTO::class));
        self::assertSame([[self::AGENT, null]], $this->executors[self::TARGET]->executed);
    }

    /**
     * The new copy writes as soon as it is started, so an order that left too early would be overtaken here.
     *
     * Red without the same wait in {@see ClusterPlacement::trackLocalStop()}: the last write of the source
     * lands on the reader over the row of the target.
     */
    public function testTheReaderKeepsTheRowOfTheNewCopy(): void
    {
        $this->agentOnTheTarget();
        $this->runningOnTheSource();
        $this->sourceToReader->hold(self::SOURCE);
        $this->move();
        $this->sourceToReader->release(self::SOURCE);
        $this->network->run();
        $this->workerStarted(self::TARGET);

        self::assertEquals([new MoveEnd(MoveOutcome::Moved, self::TARGET)], $this->ends);
        self::assertSame(
            [[self::SOURCE, 'first'], [self::SOURCE, 'last'], [self::TARGET, 'moved']],
            $this->masters[self::READER]->applied,
        );
        self::assertSame('moved', $this->rowAtTheReader());
        self::assertSame(self::TARGET, $this->masters[self::READER]->originOf(self::COLLECTION, self::ROW));
    }

    /**
     * An operator's restart with a move stops the source by the same order, so its target waits the same way.
     *
     * Red without the same wait in {@see ClusterPlacement::trackLocalStop()}: a rule kept for the planned
     * stop alone would still start the target here.
     */
    public function testAnOperatorRestartElsewhereStartsTheTargetOnlyOnceTheReaderAnsweredTheLastWrite(): void
    {
        $this->agentOnTheTarget();
        $this->runningOnTheSource();
        $this->sourceToReader->hold(self::SOURCE);
        $placement = $this->placements[self::LEADER];
        $replies = [];
        $reply = static function (?string $nodeId, ?string $failure) use (&$replies): void {
            $replies[] = [$nodeId, $failure];
        };

        $this->network->within(self::LEADER, static fn () => $placement->restartElsewhere(
            self::AGENT, null, self::SOURCE, self::TARGET, reply: $reply,
        ));
        $this->network->run();

        $stops = $this->delivered($this->sourceToLeader, self::LEADER, PeerStopAgentDTO::class);
        self::assertCount(1, $stops);
        self::assertFalse($stops[0]->planned);
        self::assertSame([[self::AGENT, null]], $this->executors[self::SOURCE]->revoked, 'The source has stopped its copy');
        self::assertSame([[self::SOURCE, 'first']], $this->masters[self::READER]->applied);
        self::assertSame([], $this->confirmedStops());
        self::assertSame([], $this->delivered($this->targetToLeader, self::LEADER, PeerPlaceAgentDTO::class));
        self::assertSame([], $this->executors[self::TARGET]->executed);
        self::assertSame([], $replies);

        $this->sourceToReader->release(self::SOURCE);
        $this->network->run();
        $this->workerStarted(self::TARGET);

        self::assertSame(
            [[self::SOURCE, 'first'], [self::SOURCE, 'last'], [self::TARGET, 'moved']],
            $this->masters[self::READER]->applied,
        );
        self::assertCount(1, $this->delivered($this->targetToLeader, self::LEADER, PeerPlaceAgentDTO::class));
        self::assertSame([[self::AGENT, null]], $this->executors[self::TARGET]->executed);
        self::assertSame([[self::TARGET, null]], $replies);
    }

    /**
     * @param string $nodeId Node to add, taking part in placement
     * @param NodeRole $role Role it announces
     * @param list<string> $capabilities Tags it advertises
     */
    private function node(string $nodeId, NodeRole $role, array $capabilities = []): void
    {
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        $this->network->addNode($nodeId, $role, $capabilities, router: new SignalRouter(), rt: $runtime);
        $server = $this->network->server($nodeId);
        $executor = new NativePlacementExecutor();
        $placement = new ClusterPlacement($nodeId, $server, $executor);
        $this->network->within($nodeId, static function () use ($server, $placement): void {
            Closure::bind(static function () use ($server, $placement): void {
                $server->placement = $placement;
                if ($server->localIdentity->role === NodeRole::Slave) {
                    $server->membershipLeadership = new MembershipLeadership();
                    Hilos::$cluster->registerLeadership($server->membershipLeadership);
                }
            }, null, PeerServer::class)();
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
        });
        $this->executors[$nodeId] = $executor;
        $this->placements[$nodeId] = $placement;
    }

    /** Gives the leader a consensus over itself alone and elects it. */
    private function lead(): void
    {
        $server = $this->network->server(self::LEADER);
        $events = new PlacementEvents($this->placements[self::LEADER]);
        $this->network->within(self::LEADER, static function () use ($server, $events): void {
            $coordinator = new ClusterCoordinator(
                new ClusterConsensusConfig(self::LEADER, [self::LEADER], 1, 1000, 1000, 100), $server, $events,
            );
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
            Hilos::$cluster->registerMembershipObserver($events);
            $coordinator->tick(1000.0);
            $coordinator->tick(1002.0);
            self::assertSame(self::LEADER, $coordinator->leaderId());
        });
    }

    /** @param string $nodeId Node whose master sends and applies the row; every one but the source reads it */
    private function master(string $nodeId): void
    {
        $server = $this->network->server($nodeId);
        $this->masters[$nodeId] = $this->network->within($nodeId, static function () use ($nodeId, $server): PlannedMoveWriteOrderMaster {
            $master = new PlannedMoveWriteOrderMaster();
            $master->registerServer(new DaemonManagerRtSyncPeerTestWorkerServer());
            Hilos::$cluster->registerRtSyncSink($master);
            if ($nodeId !== self::SOURCE) {
                $agents = $master->getAgentManagerDaemon();
                $agents->handleSourceInterest(new WorkerSourceInterestDTO([self::COLLECTION], [], 1), 0);
                $agents->rtCopyConfirmation()->announce([self::COLLECTION], [], null);
                PeerSourceInterestFrames::publish($server, [self::COLLECTION], []);
            }

            return $master;
        });
        $this->network->registerMaster($nodeId, $this->masters[$nodeId]);
    }

    /** The copy on the source writes the row when it starts and once more while it is being stopped. */
    private function agentOnTheSource(): void
    {
        $master = $this->masters[self::SOURCE];
        $this->executors[self::SOURCE]->executing = static function () use ($master): void {
            $master->agentClaims(self::AGENT, self::COLLECTION);
            $master->agentWrites(new RtSyncCreatedSignalData(self::COLLECTION, self::ROW, [
                DaemonManagerRtSyncPeerTestState::id => self::ROW,
                DaemonManagerRtSyncPeerTestState::name => 'first',
            ]));
        };
        $this->executors[self::SOURCE]->revoking = static function () use ($master): void {
            $master->agentWrites(new RtSyncUpdatedSignalData(
                self::COLLECTION, self::ROW, [DaemonManagerRtSyncPeerTestState::name => 'last'],
            ));
            $master->agentReleases(self::AGENT);
        };
    }

    /** The copy on the target writes over the row it already reads, as soon as it is started. */
    private function agentOnTheTarget(): void
    {
        $master = $this->masters[self::TARGET];
        $this->executors[self::TARGET]->executing = static function () use ($master): void {
            $master->agentClaims(self::AGENT, self::COLLECTION);
            $master->agentWrites(new RtSyncUpdatedSignalData(
                self::COLLECTION, self::ROW, [DaemonManagerRtSyncPeerTestState::name => 'moved'],
            ));
        };
    }

    /** Joins every node with every other and leaves the agent running on the source, its first row at the reader. */
    private function runningOnTheSource(): void
    {
        $this->sourceToLeader = $this->network->link(self::SOURCE, self::LEADER);
        $this->targetToLeader = $this->network->link(self::TARGET, self::LEADER);
        $this->network->link(self::READER, self::LEADER);
        $this->sourceToReader = $this->network->link(self::SOURCE, self::READER);
        $this->network->link(self::TARGET, self::READER);
        $this->network->link(self::SOURCE, self::TARGET);
        $this->network->run();
        $this->settle();
        $placement = $this->placements[self::LEADER];
        self::assertSame(self::SOURCE, $this->network->within(self::LEADER, static fn (): ?string =>
            $placement->placeAgentOnBestNode(self::AGENT, null)));
        $this->network->run();
        $this->workerStarted(self::SOURCE);
        self::assertSame('first', $this->rowAtTheReader());
        self::assertSame(self::SOURCE, $this->masters[self::READER]->originOf(self::COLLECTION, self::ROW));
    }

    private function move(): void
    {
        $placement = $this->placements[self::LEADER];
        $verdict = $this->network->within(self::LEADER, fn () => $placement->movePlanned(self::AGENT, null, function (MoveEnd $end): void {
            $this->ends[] = $end;
        }));
        self::assertTrue($verdict->isAllowed());
        $this->network->run();
    }

    /** @param string $nodeId Node whose worker confirms the copy it was ordered to start */
    private function workerStarted(string $nodeId): void
    {
        $placement = $this->placements[$nodeId];
        $this->network->within($nodeId, static fn () => $placement->noteAgentStarted(
            self::AGENT, null, placementId: $placement->localPlacementId(self::AGENT),
        ));
        $this->network->run();
        $this->settle();
    }

    /** Lets the leader take in what it was told. A fact queues its address once more, so one pass is not enough. */
    private function settle(): void
    {
        $placement = $this->placements[self::LEADER];
        for ($pass = 0; $pass < 3; ++$pass) {
            $this->network->within(self::LEADER, static fn () => $placement->tick(
                hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND,
            ));
            $this->network->run();
        }
    }

    /** @return list<PeerAgentStatusDTO> Answers "stopped" of the source that reached the leader */
    private function confirmedStops(): array
    {
        $replies = array_map(static fn (PeerRequestOutcomeDTO $outcome): ?PeerDTO => $outcome->reply,
            $this->delivered($this->sourceToLeader, self::SOURCE, PeerRequestOutcomeDTO::class));

        return array_values(array_filter($replies, static fn (?PeerDTO $reply): bool =>
            $reply instanceof PeerAgentStatusDTO && $reply->state === PlacementState::Stopped));
    }

    /**
     * @template T of PeerDTO
     * @param ScriptedPeerPipe $pipe Connection to look at
     * @param string $from Node that sent the frames
     * @param class-string<T> $class Frames to take
     * @return list<T> Those of them the other end has read, in order
     */
    private function delivered(ScriptedPeerPipe $pipe, string $from, string $class): array
    {
        return array_values(array_filter(
            array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($from)),
            static fn (PeerDTO $frame): bool => $frame instanceof $class,
        ));
    }

    /** @return ?string What the row says on the reader */
    private function rowAtTheReader(): ?string
    {
        return $this->network->within(self::READER, static function (): ?string {
            self::assertInstanceOf(DaemonManagerRtSyncPeerTestRtContext::class, Hilos::$rt);
            $row = Hilos::$rt->rows->get(self::ROW);

            return $row instanceof DaemonManagerRtSyncPeerTestState ? $row->name : null;
        });
    }
}

/** A real master whose agent speaks through the door of a worker's link, and which remembers what it was sent. */
final class PlannedMoveWriteOrderMaster extends DaemonManager
{
    /** @var list<array{string, mixed}> Origin and value of every write of another node, in the order they came */
    public array $applied = [];

    /** @var int Writes the agent of this node has streamed */
    private int $written = 0;

    /**
     * @param string $agentId Agent that starts on this node
     * @param string $collectionKey RT collection it owns
     */
    public function agentClaims(string $agentId, string $collectionKey): void
    {
        $this->agentManagerDaemon->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO($agentId, [$collectionKey]));
    }

    /** @param string $agentId Agent that no longer owns anything on this node */
    public function agentReleases(string $agentId): void
    {
        $this->agentManagerDaemon->handleRtSourceReleased(new WorkerRtSourceReleasedDTO($agentId));
    }

    /** @param RtSyncSignalDataInterface $write Write of the agent, handed on to the peers before this returns */
    public function agentWrites(RtSyncSignalDataInterface $write): void
    {
        $handedOn = false;
        $this->agentManagerDaemon->handleWorkerRtSyncStream(
            RtSyncStreamOperation::fromSignalData($write, ++$this->written),
            static function (bool $applied) use (&$handedOn): void {
                $handedOn = $applied;
            },
        );
        Closure::bind(static function (DaemonManager $master): void {
            $master->rtWork->beginPass();
            $master->dispatchSignals();
        }, null, DaemonManager::class)($this);
        PlannedMoveWriteOrderNetworkTest::assertTrue($handedOn);
    }

    /**
     * @param string $collectionKey RT collection of the row
     * @param string $stateId Row to ask about
     * @return ?string Node this master holds the row from
     */
    public function originOf(string $collectionKey, string $stateId): ?string
    {
        return $this->agentManagerDaemon->rtReplicaOriginMap()->nodeOfRow($collectionKey, $stateId);
    }

    /**
     * @param string $originNodeId Node the write happened on
     * @param string $signalType RT sync signal type the frame carried
     * @param SignalDTO $signal RT sync signal to apply
     * @param bool $partialOwner Whether the origin holds only part of the right over the collection
     * @param ?RtReplicaConfirmation $receipt Taken when the fact arrived
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function applyRemoteRtSync(
        string $originNodeId,
        string $signalType,
        SignalDTO $signal,
        bool $partialOwner = false,
        ?RtReplicaConfirmation $receipt = null,
        ?SignalDispatch $origin = null,
    ): void {
        $this->applied[] = [$originNodeId, $signal->data->row[DaemonManagerRtSyncPeerTestState::name] ?? null];
        parent::applyRemoteRtSync($originNodeId, $signalType, $signal, $partialOwner, $receipt, $origin);
    }

    /** @return SignalRouter Router of the node this master runs on */
    protected function createSignalRouter(): SignalRouter
    {
        return Hilos::$sr;
    }

    /** @return AgentManagerDaemon Roster that starts nothing by itself: the executor's hooks are the agent */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new ReaderNativeAgents();
    }
}
