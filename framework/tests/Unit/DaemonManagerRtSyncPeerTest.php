<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Tests\Unit\Cluster\Peer\PeerSourceInterestFrames;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Core\Agent\Daemon\AgentStartSink;
use Closure;
use Generator;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\RtRowValues;
use LogicException;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\Row\RtRowKind;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowCodec;
use Hilos\Runtime\RtSnapshot;
use Hilos\TruthSource\RtReplicaConfirmation;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotDeadlines;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotOutcome;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\RtClaimMesh;
use Hilos\Cluster\RtSyncMesh;
use Hilos\Cluster\SourceInterestMesh;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Daemon\DaemonNodeAgentDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Daemon\RtHolderQuery;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\RtReplicaOfferBuild;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\RtSnapshotRead;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\Snapshot\RtWorkScheduler;
use Hilos\Runtime\State\Collection\HilosSessionRotations;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\State\Item\HilosSessionRotation as StateHilosSessionRotation;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\TruthSource\RtReplicaOriginMap;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSnapshotRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ReflectionMethod;
use ReflectionProperty;
use WeakReference;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;

/**
 * How an RT write travels between the nodes of a cluster (HIL-586).
 *
 * An RT collection has exactly one truth source in the whole cluster, so replication is
 * one-way and there is nothing to arbitrate: the node the write happened on announces the
 * fact, and every other node applies it to a copy it never writes to itself. What is pinned
 * here is the shape that keeps that true — the fact leaves the owning node, it is applied on
 * the receiving node and handed to that node's own workers, and it stops there.
 *
 * The last one is the load-bearing case. Phase-1 of this cluster died on a gossip echo, and
 * the defense chosen instead of hop counters was structural: a received frame is never passed
 * on. A change that starts forwarding replicas would read as harmless and would take the mesh
 * down under two nodes and one busy collection.
 */
final class DaemonManagerRtSyncPeerTest extends TestCase
{
    /** @var string Node these cases run on, and the id its own cluster-router row carries */
    public const string LOCAL_NODE = 'node-a';

    /** @var string Node the replicas in these cases arrive from */
    public const string REMOTE_NODE = 'node-b';

    /** @var string Row id every case syncs */
    public const string ROW_ID = '7';

    /** @var string Row of the same collection that a THIRD node owns, in the freezing cases */
    public const string NEIGHBOUR_ROW_ID = '8';

    /** @var string Row of the same collection that this node wrote itself */
    public const string OWN_ROW_ID = '9';

    /** @var float Microtime the freezing cases lose their link at */
    public const float FROZE_AT = 1000.5;

    /** @var string One-time rotation ticket the session cases hand around */
    public const string TICKET = 'ticket-1';

    private ?ClusterContext $previousCluster;

    protected function setUp(): void
    {
        $this->previousCluster = Hilos::$cluster;
        Hilos::$cluster = null;
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = $this->previousCluster;
        Hilos::$sr = null;
        Hilos::$rt = null;
        // Process-wide, so without this one case's frozen rows would be read by the next.
        RtStaleness::reset();

        parent::tearDown();
    }

    /**
     * What makes the write this node's to announce is an agent of this node owning the
     * collection - the map says so, and everything below turns on it.
     *
     * @throws AgentException When routing the signal fails
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAnRtWriteOnThisNodeIsAnnouncedToTheMeshOnce(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $daemon->queueRtSyncCreated('Ada');
        $daemon->dispatch();

        $this->assertSame(
            [$daemon->peerServer],
            $daemon->announcedThrough,
            'The dispatch pass announces through the peer server it already found for this pass',
        );
        $announced = $daemon->mesh->singleAnnouncement();
        $this->assertSame(SignalTypeConstants::RT_SYNC_CREATED, $announced->signalType);
        $this->assertSame(SignalTypeConstants::RT_SYNC_CREATED, $announced->signal->signalType->getType());
    }

    /**
     * A worker's write handed to this master's dispatch, and the report of its agent's stop read
     * right behind it, as the worker's link hands both on: the cluster's placement hears of the stop
     * only once the write is announced to the mesh, so the leader, which places the agent anew on
     * that word, never does so ahead of the old instance's last write.
     *
     * @throws AgentException When routing the signal fails
     * @throws InvalidArgumentException When the signal name is empty
     * @throws InvalidFormatException When the write cannot be streamed
     */
    public function testThePlacementHearsOfAStopOnlyBehindTheStoppedAgentsWriteAnnouncement(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $placementMesh = new DaemonManagerRtSyncPeerTestPlacementMesh();
        $placement = new ClusterPlacement(self::LOCAL_NODE, $placementMesh, new DaemonManagerRtSyncPeerTestPlacementExecutor());
        $topics = PlacementTopicsFixture::forPlacement($placement);
        $order = new PlacementId(self::REMOTE_NODE, 0, 1);
        PlaceRequestFixture::receive($placement, self::REMOTE_NODE, new PeerPlaceAgentDTO('rooms_agent', '9', $order));
        $initialFrames = $topics->subscribe(self::REMOTE_NODE);
        $this->assertCount(2, $initialFrames);
        $recipient = $topics->session(self::REMOTE_NODE);
        $positioned = [];
        // Acknowledge the first snapshots and observe subsequent positions on the same subscription.
        $this->assertTrue($recipient->session->attach(
            static function (): void {},
            count($initialFrames),
            static function (PeerSession $session, int $first, int $last) use ($daemon, $recipient, &$positioned): void {
                while (($envelope = $session->takeNext($last, 0)) !== null) {
                    $frame = PeerDTO::fromWire($envelope->payload);
                    $positioned[] = [$recipient->nodeId, $frame, count($daemon->mesh->announcements)];
                }
            },
        ));
        $cluster = new ClusterContext();
        $cluster->registerPlacement($placement);
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = $cluster;
        $agents = $daemon->getAgentManagerDaemon();
        $agentId = (string)$agents->buildAgentId('rooms_agent', '9');
        $agents->addAgent($agentId, new DaemonNodeAgentDaemon(), 1, false);
        $write = $daemon->rtSyncCreated('Ada')->data;
        $this->assertInstanceOf(RtSyncCreatedSignalData::class, $write);

        try {
            $agents->handleWorkerRtSyncStream(
                RtSyncStreamOperation::fromSignalData($write, 1),
                static function (bool $applied): void {
                },
            );
            $agents->handleAgentStopped(new WorkerAgentStoppedDTO($agentId));
            $this->assertFalse($agents->hasAgent($agentId), 'The roster lets the agent go at the report');
            $this->assertSame([], $positioned, 'The leader hears nothing while the write waits for its dispatch');
            $this->assertSame([], $placementMesh->sent, 'No direct placement frame was sent before dispatch');

            $daemon->dispatch();
        } finally {
            Hilos::$cluster = $previousCluster;
        }

        $this->assertFalse($agents->hasAgent($agentId), 'The agent stays out of the roster after dispatch');
        $this->assertCount(1, $positioned, 'The leader is told of the stop exactly once');
        [$nodeId, $frame, $announcements] = $positioned[0];
        $this->assertSame(self::REMOTE_NODE, $nodeId);
        $this->assertInstanceOf(PeerTopicChangeDTO::class, $frame);
        $this->assertSame(PeerTopicName::HostedAgents, $frame->topic);
        $this->assertEquals(new HostedAgentsChange(new HostedAgentRemoval('rooms_agent', '9', $order)), $frame->change);
        $this->assertSame(1, $announcements, 'The stop follows the announcement of the write read before it');
        $this->assertSame([], $placementMesh->sent, 'The entire stop sends no direct placement frames');
    }

    /**
     * The agent that alone owns a collection on this node writes a row, and the release of what it
     * owned is read right behind the write, as the worker's link hands both on: the claim stays until
     * the dispatch has handed the write to the mesh, so the write is still this node's to announce,
     * and goes only then.
     *
     * @throws AgentException When routing the signal fails
     * @throws InvalidArgumentException When the signal name is empty
     * @throws InvalidFormatException When the write cannot be streamed
     */
    public function testASoleOwnersLastWriteIsAnnouncedAheadOfTheReleaseReadBehindIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $agents = $daemon->getAgentManagerDaemon();
        $write = $daemon->rtSyncCreated('Ada')->data;
        $this->assertInstanceOf(RtSyncCreatedSignalData::class, $write);

        $agents->handleWorkerRtSyncStream(
            RtSyncStreamOperation::fromSignalData($write, 1),
            static function (bool $applied): void {
            },
        );
        $agents->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('rooms_agent'));
        $this->assertTrue($agents->rtNodeSourceMap()->owns(DaemonManagerRtSyncPeerTestRtContext::ROWS),
            'The claim stands while the write waits for its dispatch');

        $daemon->dispatch();

        $this->assertCount(1, $daemon->mesh->announcements, 'The write read before the release is announced to the mesh');
        $this->assertFalse($agents->rtNodeSourceMap()->owns(DaemonManagerRtSyncPeerTestRtContext::ROWS),
            'The claim goes once the write is handed to the mesh');
    }

    /**
     * The release of an agent's claim waits behind a write, and the agent, started anew on this node,
     * claims the collection again before the write is handed on: the new claim stands - the old
     * instance's release no longer speaks for the agent.
     *
     * @throws AgentException When routing the signal fails
     * @throws InvalidArgumentException When the signal name is empty
     * @throws InvalidFormatException When the write cannot be streamed
     */
    public function testAClaimNotedAnewWhileTheOldReleaseWaitsBehindAWriteStands(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $agents = $daemon->getAgentManagerDaemon();
        $write = $daemon->rtSyncCreated('Ada')->data;
        $this->assertInstanceOf(RtSyncCreatedSignalData::class, $write);

        $agents->handleWorkerRtSyncStream(
            RtSyncStreamOperation::fromSignalData($write, 1),
            static function (bool $applied): void {
            },
        );
        $agents->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('rooms_agent'));
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $daemon->dispatch();

        $this->assertCount(1, $daemon->mesh->announcements, 'The write is announced under the claim noted anew');
        $this->assertTrue($agents->rtNodeSourceMap()->owns(DaemonManagerRtSyncPeerTestRtContext::ROWS),
            'The claim of the agent started anew stands');
    }

    /**
     * The signal is announced whole rather than unpacked into fields of a frame, so the peers
     * apply the very fact this node's worker produced.
     *
     * @throws AgentException When routing the signal fails
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheAnnouncementCarriesTheWrittenRowItself(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $daemon->queueRtSyncCreated('Ada');
        $daemon->dispatch();

        $data = $daemon->mesh->singleAnnouncement()->signal->data;
        $this->assertInstanceOf(RtSyncCreatedSignalData::class, $data);
        $this->assertSame(DaemonManagerRtSyncPeerTestRtContext::ROWS, $data->collectionKey);
        $this->assertSame(self::ROW_ID, $data->stateId);
        $this->assertSame('Ada', $data->row[DaemonManagerRtSyncPeerTestState::name] ?? null);
    }

    /**
     * A DB fact travels the same branch of the dispatch pass and must not be announced: the
     * nodes share one database, so a peer applying it would be writing a second copy of one
     * write.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testADatabaseSyncTravellingTheSameBranchIsNotAnnounced(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();

        $daemon->announce($this->dbSyncCreated());

        $this->assertSame([], $daemon->mesh->announcements);
    }

    /**
     * A write no agent of this node stands behind is not this node's to announce, and the
     * protected-mode freeze row is the framework's own case of it: every master registers itself
     * as its truth source and writes its own node's copy - the leader by decision, each follower
     * in reaction to the peer frame carrying that decision. Announced, one node's freeze would
     * overwrite another's, and the receiving side could not refuse it: the ownership map is built
     * from what agents report, and no agent stands behind this write to be reported.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheFreezeRowEveryMasterWritesItselfIsNotAnnounced(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();

        $daemon->announce($daemon->protectedModeFrozen());

        $this->assertSame(
            [],
            $daemon->mesh->announcements,
            'A collection this node writes on its own behalf stays this node\'s business',
        );
    }

    /**
     * The one collection a master writes beside its owning agent, and the reason the filter above
     * is not simply "what the map says". The agent announces a rotation from a worker, and the
     * master that receives the 101 spending its ticket burns the row (HIL-582) - on whichever
     * node that connection lands, agent or no agent. A burn kept at home would leave the spent
     * ticket standing where the agent lives, good for a second handshake until its TTL runs out.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheBurnOfASpentTicketIsAnnouncedThoughNoAgentHereOwnsTheStore(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();

        $daemon->announce($daemon->rotationBurned(self::TICKET));

        $announced = $daemon->mesh->singleAnnouncement();
        $this->assertSame(SignalTypeConstants::RT_SYNC_DELETED, $announced->signalType);
        $this->assertSame(SignalTypeConstants::RT_SYNC_DELETED, $announced->signal->signalType->getType());
    }

    /**
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAnRtWriteIsAnnouncedNowhereWhenTheNodeIsOffCluster(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();

        $daemon->announceWithoutMesh($daemon->rtSyncCreated('Ada'));

        $this->assertSame([], $daemon->mesh->announcements);
    }

    /**
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaFromAnotherNodeLandsInThisNodesCopy(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();

        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $state = $collection->get(self::ROW_ID);
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestState::class, $state);
        $this->assertSame('Grace', $state->name);
    }

    /**
     * The workers keep their own copy of RT state, so a replica the master applied and kept to
     * itself would leave every subscriber on this node reading the row that never changed.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaFromAnotherNodeReachesThisNodesWorkers(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $this->assertSame([SignalTypeConstants::RT_SYNC_CREATED], $daemon->workerServer->frameTypes());
    }

    /**
     * The other half of the same rule (HIL-717): a worker that does not read the collection is not
     * written to. It could not apply the frame - it holds no copy to apply it into - so the frame
     * would be a socket write, a decode and a lookup, all of it to reach nobody.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaSkipsAWorkerThatDoesNotReadTheCollection(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->workerReads(StateHilosSessionRotation::RT_COLLECTION);

        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $this->assertSame([], $daemon->workerServer->frameTypes());
    }

    /**
     * A worker that let go of one collection keeps receiving the others: the report replaces the
     * whole list, so the frames have to follow the list and not the last thing that changed.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAWorkerThatDroppedOneCollectionStillHearsAboutTheRest(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->workerReads(DaemonManagerRtSyncPeerTestRtContext::ROWS);

        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $this->assertSame([SignalTypeConstants::RT_SYNC_CREATED], $daemon->workerServer->frameTypes());
    }

    /**
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaFromAnotherNodeIsNotAnnouncedOnwards(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $this->assertSame(
            [],
            $daemon->mesh->announcements,
            'A received replica is applied, never passed on: one hop is the whole echo defense',
        );
    }

    /**
     * The node-level half of the same addressing: what this node reads is told to the mesh, so
     * the nodes writing those collections know a frame about them is worth a hop here.
     */
    public function testTheMeshIsToldWhichCollectionsThisNodeReads(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();

        $daemon->announceInterest();

        $this->assertSame(
            [[DaemonManagerRtSyncPeerTestRtContext::ROWS, StateHilosSessionRotation::RT_COLLECTION]],
            $daemon->mesh->interests,
        );
    }

    /**
     * And only when it moved. The loop runs this step every pass, and a node whose readers are
     * settled would otherwise announce the same list a thousand times a second.
     */
    public function testAUnionThatHasNotMovedIsAnnouncedOnlyOnce(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();

        $daemon->announceInterest();
        $daemon->announceInterest();

        $this->assertCount(1, $daemon->mesh->interests);
    }

    public function testLargeReaderUnionsUseTheGuardedSourceFifoAndAnnounceOnlyCompleteOrderedPairs(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->announceInterest();
        $daemon->askForMissing();
        $daemon->mesh->interests = [];
        $daemon->mesh->dbInterests = [];
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        $names = [];
        for ($index = 0; $index < 8192; $index++) {
            $names[] = 'reader-' . $index;
        }
        try {
            $daemon->workerReads(...$names);
            $daemon->announceInterest();
            self::assertSame([], $daemon->mesh->interests, 'A large AFTER pair cannot be built by the report callback');
            $daemon->dispatch();
            $daemon->announceInterest();
            self::assertSame([], $daemon->mesh->interests, 'One guarded portion cannot publish a partial reader list');
            for ($portion = 0; $portion < 1024 && $daemon->mesh->interests === []; $portion++) {
                $daemon->dispatch();
                $daemon->announceInterest();
            }
            self::assertSame([$names], $daemon->mesh->interests);
            self::assertSame([[]], $daemon->mesh->dbInterests, 'Both original kinds leave in the same complete announcement');
            $daemon->anotherWorkerReads(...$names);
            for ($portion = 0; $portion < 1024; $portion++) {
                $daemon->dispatch();
                $daemon->announceInterest();
            }
            self::assertSame([$names], $daemon->mesh->interests, 'A large equal ordered pair remains silent after bounded comparison');
            self::assertSame([[]], $daemon->mesh->dbInterests);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($daemon);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    /**
     * A second worker taking up a collection this node already read changes who holds it here,
     * not whether the node does - and the mesh is told the latter. This is the ordinary case: a
     * page subscribing on another worker would otherwise be a frame to every peer.
     */
    public function testASecondWorkerReadingWhatIsAlreadyReadIsNotNewsForTheMesh(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->announceInterest();

        $daemon->anotherWorkerReads(DaemonManagerRtSyncPeerTestRtContext::ROWS);
        $daemon->announceInterest();

        $this->assertCount(1, $daemon->mesh->interests);
    }

    /**
     * The collection whose last reader here went away is announced as gone, and the peers stop
     * spending hops on it.
     */
    public function testACollectionNobodyReadsAnyMoreIsTakenOutOfTheAnnouncement(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->announceInterest();
        $daemon->askForMissing();

        $daemon->workerReads(DaemonManagerRtSyncPeerTestRtContext::ROWS);
        $daemon->announceInterest();

        $this->assertSame(
            [[DaemonManagerRtSyncPeerTestRtContext::ROWS]],
            array_slice($daemon->mesh->interests, 1),
        );
    }

    /**
     * A worker that died reports nothing, so its link gives its list back - and the node that is
     * left reading nothing says exactly that. An empty list is not the absence of news: without
     * it the mesh would go on addressing this node forever.
     */
    public function testANodeLeftReadingNothingAnnouncesAnEmptyList(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->announceInterest();
        $daemon->askForMissing();

        $daemon->workerLinkClosed(DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX);
        $daemon->announceInterest();

        $this->assertSame([[]], array_slice($daemon->mesh->interests, 1));
    }

    /**
     * What a node reads stands beside what it owns in the inspect reply, and that is the whole
     * outside view of addressing: an operator asking why a row did or did not arrive on a node is
     * asking this flag. Both halves come from the maps the delivery logic itself reads.
     */
    public function testTheInspectReplyNamesWhatThisNodeReadsBesideWhatItOwns(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->workerReads(DaemonManagerRtSyncPeerTestRtContext::ROWS);

        $collections = $daemon->inspectRtReplicas()[ClusterCommandConstants::FIELD_RT_COLLECTIONS];

        $this->assertTrue(
            $collections[DaemonManagerRtSyncPeerTestRtContext::ROWS][ClusterCommandConstants::FIELD_RT_READ],
        );
        $this->assertFalse(
            $collections[StateHilosSessionRotation::RT_COLLECTION][ClusterCommandConstants::FIELD_RT_READ],
        );
    }

    /**
     * The defect this ticket is about, in the only form a running node can notice it: a replica
     * for a collection this node owns means the collection has a truth source on two nodes. The
     * model has no arbitration, so the only honest answer is to keep what this node wrote, drop
     * the other write and name whose it was.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaForACollectionThisNodeOwnsIsDroppedAndTheSplitIsNamed(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        ob_start();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $logged = (string)ob_get_clean();

        $this->assertFalse($collection->has(self::ROW_ID), 'The local write stands; the remote one is refused');
        $this->assertSame([], $daemon->workerServer->frameTypes());
        $this->assertStringContainsString(DaemonManagerRtSyncPeerTestRtContext::ROWS, $logged);
        $this->assertStringContainsString('truth sources on two nodes', $logged);
        $this->assertStringContainsString(self::REMOTE_NODE, $logged);
    }

    /**
     * The narrowing HIL-688 put on that refusal, from the receiving side. A node that says in
     * the frame it holds only part of the right over the collection is not a second owner: the
     * arrangement is that each node writes the operations it was granted, and refusing the other
     * half would break the very thing the operation axis was built for. Nothing is logged - a
     * line per legitimate write would bury the one line that means something.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaFromAPartialOwnerIsAppliedByTheNodeThatOwnsTheRest(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        ob_start();
        $daemon->receive($daemon->rtSyncCreated('Grace'), partialOwner: true);
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has(self::ROW_ID), 'A co-owner wrote what it was entitled to write');
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * The other side of the same narrowing: this node owns the collection only partly, so it has
     * no standing to call another node's write a split - it does not hold the whole truth about
     * the collection to begin with.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testANodeThatOwnsOnlyPartOfACollectionRefusesNothing(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'rooms_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
        );

        ob_start();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has(self::ROW_ID), 'Holding part of a right is no ground to refuse the rest');
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * And the mark is not a way out of the refusal: a frame claiming the whole right, arriving
     * where the whole right is already held, is the split whatever else changed around it.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaClaimingTheWholeRightIsStillDroppedWhereItIsHeld(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS], ['someOtherCollection']);

        ob_start();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $logged = (string)ob_get_clean();

        $this->assertFalse($collection->has(self::ROW_ID));
        $this->assertStringContainsString('truth sources on two nodes', $logged);
    }

    /**
     * The fleet arrangement, which is what the row axis is for: every node of the mesh runs an
     * agent writing its own rows of one shared collection. A frame about a row this node did not
     * claim is ordinary traffic and is applied, workers and all - before HIL-589 the map knew
     * only collections, so this very frame read as a split and the fleet never converged.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaAboutARowThisNodeDidNotClaimIsApplied(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        ob_start();
        $daemon->receive($daemon->rtSyncCreated('Grace', '9'));
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has('9'), 'The rows this node never claimed are the neighbour\'s to write');
        $this->assertSame([SignalTypeConstants::RT_SYNC_CREATED], $daemon->workerServer->frameTypes());
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * And the same claim still refuses a frame about the row it does hold: two nodes writing one
     * entity is the split, told apart from the case above by the row alone. The line is the one
     * the collection-wide guard has always printed - what changed is the question, not the form
     * of the answer.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaAboutTheRowThisNodeClaimedIsDroppedAndTheSplitIsNamed(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        ob_start();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $logged = (string)ob_get_clean();

        $this->assertFalse($collection->has(self::ROW_ID), 'The entity this node owns stays as this node wrote it');
        $this->assertSame([], $daemon->workerServer->frameTypes());
        $this->assertStringContainsString(DaemonManagerRtSyncPeerTestRtContext::ROWS, $logged);
        $this->assertStringContainsString('truth sources on two nodes', $logged);
        $this->assertStringContainsString(self::REMOTE_NODE, $logged);
    }

    /**
     * A frame about a row of this node's own set is applied, even one claiming the whole right:
     * judging frames, a claim over a set speaks for no row, since set keys are not compared at
     * runtime (owner's decision, HIL-1114). The hand-over of the set (HIL-1116) left that alone.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testADeltaAboutARowOfThisNodesSetIsApplied(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountSetCollection();
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );

        ob_start();
        $daemon->receive($daemon->rtSyncCreatedInSet('a', '42', 'Grace'));
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has('a'));
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * An owner of named rows announces its writes as a partial owner would, because that is what
     * it is on the row axis: the rest of the collection belongs to somebody, and the receiving
     * node must not read this fact as a claim over it.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAnOwnerOfNamedRowsAnnouncesWithTheMark(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        $daemon->announce($daemon->rtSyncCreated('Ada'));

        $this->assertTrue($daemon->mesh->singleAnnouncement()->partialOwner);
    }

    /**
     * What this node announces says how completely it owns what it wrote, because the node on
     * the other end judges the frame by exactly that.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAPartialOwnerSaysSoInWhatItAnnounces(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'rooms_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
        );

        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->announce($daemon->rtSyncCreated('Ada'));

        $this->assertTrue($daemon->mesh->singleAnnouncement()->partialOwner);
    }

    /**
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAWholeOwnerAnnouncesWithoutTheMark(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $daemon->announce($daemon->rtSyncCreated('Ada'));

        $this->assertFalse($daemon->mesh->singleAnnouncement()->partialOwner);
    }

    /**
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaForACollectionOwnedElsewhereIsApplied(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent('other_agent', ['someOtherCollection']);

        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $this->assertTrue($collection->has(self::ROW_ID), 'Owning one collection says nothing about another');
    }

    /**
     * The receiving half of the co-written store: here an agent of this node does own the
     * collection, so the guard above would refuse the frame as a split - and refusing this one
     * is exactly what leaves a spent ticket usable. The master on the far node is not a second
     * owner, it is the other half of one design.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheBurnOfASpentTicketIsAppliedWhereTheOwningAgentLives(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $rotations = $daemon->mountRotationStore();
        $rotations->add(StateHilosSessionRotation::create(self::TICKET, 'session-token', [], 0.0));
        $daemon->noteOwnAgent('session_agent', [StateHilosSessionRotation::RT_COLLECTION]);

        ob_start();
        $daemon->receive($daemon->rotationBurned(self::TICKET));
        $logged = (string)ob_get_clean();

        $this->assertFalse($rotations->has(self::TICKET), 'A ticket spent on another node is spent here too');
        $this->assertSame([SignalTypeConstants::RT_SYNC_DELETED], $daemon->workerServer->frameTypes());
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * The same burn while a frame of this master's own about the ticket is still on its way back:
     * whose frame it is comes from its stamp, so the neighbour's burn is applied rather than taken
     * for that echo, and the echo that returns afterwards does not bring the spent ticket back.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheBurnOfATicketIsAppliedWhileAnOwnFrameOfItIsInFlight(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $rotations = $daemon->mountRotationStore();
        $rotation = StateHilosSessionRotation::create(self::TICKET, 'session-token', [], 0.0);
        $rotations->add($rotation);
        $daemon->noteOwnAgent('session_agent', [StateHilosSessionRotation::RT_COLLECTION]);
        Hilos::$sr = new SignalRouter();
        Hilos::$sr->queueRtSyncSignal(
            SignalConstants::RT_SYNC_CREATED,
            new RtSyncCreatedSignalData(StateHilosSessionRotation::RT_COLLECTION, self::TICKET, $rotation->toArray()),
        );
        $ownEcho = Hilos::$sr->getNextQueuedSignal()?->data;
        $this->assertInstanceOf(RtSyncCreatedSignalData::class, $ownEcho);

        ob_start();
        $daemon->receive($daemon->rotationBurned(self::TICKET));
        $burned = !$rotations->has(self::TICKET);
        RtSyncApplicator::applyCreated($ownEcho);
        ob_end_clean();

        $this->assertTrue($burned, 'A ticket spent on another node is spent here too');
        $this->assertFalse($rotations->has(self::TICKET), 'The own echo does not bring the spent ticket back');
    }

    /**
     * The sink is reachable from the wire, so the one thing it may not do is apply whatever a
     * peer calls an RT sync: a frame declaring an RT type over a signal of another one would
     * otherwise run that other signal's apply arm on this node.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAFrameCarryingAnotherSignalThanItDeclaresIsDropped(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();

        ob_start();
        $daemon->applyRemoteRtSync(self::REMOTE_NODE, SignalTypeConstants::RT_SYNC_CREATED, $this->dbSyncCreated());
        $logged = (string)ob_get_clean();

        $this->assertFalse($collection->has(self::ROW_ID));
        $this->assertSame([], $daemon->workerServer->frameTypes());
        $this->assertStringContainsString(self::REMOTE_NODE, $logged);
    }

    /**
     * The type is not enough on its own: the apply step reads the signal type and the fan-out
     * reads its NAME, so a frame typed as an RT create and named as a database clear would be
     * refused by neither and would reach every worker of this node as that clear.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAFrameNamedAfterAnotherSyncFactThanItsTypeIsDropped(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();

        ob_start();
        $daemon->applyRemoteRtSync(
            self::REMOTE_NODE,
            SignalTypeConstants::RT_SYNC_CREATED,
            new SignalDTO(
                new SignalSource(SignalSource::RT),
                new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                new SignalName(SignalConstants::DB_SYNC_CLEARED),
                new RtSyncCreatedSignalData(
                    DaemonManagerRtSyncPeerTestRtContext::ROWS,
                    self::ROW_ID,
                    [
                        DaemonManagerRtSyncPeerTestState::id => self::ROW_ID,
                        DaemonManagerRtSyncPeerTestState::name => 'Ada',
                    ],
                ),
            ),
        );
        $logged = (string)ob_get_clean();

        $this->assertSame([], $daemon->workerServer->frameTypes(), 'Nothing reaches the workers under a false name');
        $this->assertFalse($collection->has(self::ROW_ID));
        $this->assertStringContainsString(SignalConstants::DB_SYNC_CLEARED, $logged);
    }

    /**
     * The ownership question is asked of the collection the payload names, so a payload that
     * names none cannot be judged at all - and what cannot be judged is refused, the way the
     * announcing side refuses to put such a fact on the wire. Applying it would also leave the
     * apply step converting a payload of unknown shape by a peer's word.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAFrameWhosePayloadNamesNoCollectionIsDropped(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        ob_start();
        $daemon->applyRemoteRtSync(
            self::REMOTE_NODE,
            SignalTypeConstants::RT_SYNC_CREATED,
            new SignalDTO(
                new SignalSource(SignalSource::RT),
                new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                new SignalName(SignalConstants::RT_SYNC_CREATED),
                new DaemonManagerRtSyncPeerTestOpaqueSignalData(),
            ),
        );
        $logged = (string)ob_get_clean();

        $this->assertSame([], $daemon->workerServer->frameTypes());
        $this->assertStringContainsString('names no collection', $logged);
    }

    /**
     * A node that has just come up has no history for the deltas to apply to, so the owner
     * hands the collection over whole — and whole means whole: what this node held and the
     * snapshot does not carry is gone, because the owner's copy is the truth about it.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testASnapshotReplacesTheCollectionRatherThanAddingToIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Ada'));

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, ['9' => ['id' => '9', 'name' => 'Grace']]);

        $this->assertFalse($collection->has(self::ROW_ID), 'A row the snapshot does not carry no longer exists');
        $state = $collection->get('9');
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestState::class, $state);
        $this->assertSame('Grace', $state->name);
    }

    /**
     * The workers hold their own copy, and a create alone leaves a row they already have as it
     * was — so a replacement has to reach them as a drop of what was there and a create of what
     * is, or this node would agree with the owner while its own workers did not.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheWorkersAreToldToDropWhatTheyHeldBeforeTheSnapshot(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Ada'));

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, ['9' => ['id' => '9', 'name' => 'Grace']]);

        $this->assertSame(
            [
                SignalTypeConstants::RT_SYNC_CREATED,
                SignalTypeConstants::RT_SYNC_DELETED,
                SignalTypeConstants::RT_SYNC_CREATED,
            ],
            $daemon->workerServer->frameTypes(),
            'The delta, then the drop of what it wrote, then the row the snapshot carries',
        );
    }

    /**
     * A scoped snapshot sweeps only rows from this sender within its claim. A row from another
     * origin survives there even when the sender does not carry it.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testAScopedSnapshotReplacesItsOwnRowsAndLeavesTheRestAlone(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => '8', 'name' => 'stale']));
        $daemon->originMap()->note(self::REMOTE_NODE, DaemonManagerRtSyncPeerTestRtContext::ROWS, ['8']);
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );
        $delete = null;
        $daemon->workerServer->worker()->onOperation = static function (RtSyncStreamOperation $operation) use (&$delete): void {
            if ($operation->signalType === SignalTypeConstants::RT_SYNC_DELETED) {
                $delete = $operation->signalData();
            }
        };

        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            ['9' => ['id' => '9', 'name' => 'Grace']],
            ['8', '9'],
        );

        $this->assertTrue($collection->has(self::ROW_ID), 'The row this node owns is outside the scope');
        $this->assertFalse($collection->has('8'), 'A row of the scope the frame does not carry is gone');
        $this->assertTrue($collection->has('9'));
        $this->assertSame(
            [SignalTypeConstants::RT_SYNC_DELETED, SignalTypeConstants::RT_SYNC_CREATED],
            $daemon->workerServer->frameTypes(),
            'The workers hear about the scope only: one row dropped, one row written',
        );

        $this->assertInstanceOf(RtSyncDeletedSignalData::class, $delete);
        $this->assertSame('8', $delete->stateId);
        $workerRuntime = new DaemonManagerRtSyncPeerTestRtContext();
        $workerRuntime->configure();
        Hilos::$rt = $workerRuntime;
        $workerCopy = $workerRuntime->rows;
        $workerCopy->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => '8', 'name' => 'stale']));
        $workerCopy->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $worker = $this->createStub(WorkerManager::class);
        new ReflectionProperty(WorkerManager::class, 'agentManager')->setValue($worker, $this->createStub(AgentManager::class));
        $browser = $this->createMock(BrowserContext::class);
        $browser->expects(self::once())->method('record')->with(self::callback(
            static fn (SourceChange $change): bool => RtRowValues::nativeMap($change->carriedRow()) === ['id' => '8', 'name' => 'stale'],
        ));
        $previousBrowser = Hilos::$browser;
        Hilos::$browser = $browser;
        try {
            $apply = new ReflectionMethod(WorkerManager::class, 'handleRtSyncMessage');
            RtWorkDriver::runSynchronously($apply->invoke($worker, $delete));
        } finally {
            Hilos::$browser = $previousBrowser;
        }

        $this->assertFalse($workerCopy->has('8'));
        $this->assertTrue($workerCopy->has(self::ROW_ID));
    }

    /**
     * A claim can cover a row left by a previous owner or one whose origin is unknown. Neither
     * is evidence that this sender deleted it, even when this sender's frame is empty.
     *
     * @throws InvalidFormatException When the test rows cannot be built
     */
    public function testAnEmptyNamedScopeSweepsOnlyRowsFromItsSender(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        foreach (['old' => 'old', 'foreign' => 'foreign', 'unknown' => 'unknown'] as $id => $name) {
            $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => $id, 'name' => $name]));
        }
        $daemon->originMap()->note(self::REMOTE_NODE, DaemonManagerRtSyncPeerTestRtContext::ROWS, ['old']);
        $daemon->originMap()->note('node-c', DaemonManagerRtSyncPeerTestRtContext::ROWS, ['foreign']);

        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            [],
            ['old', 'foreign', 'unknown'],
        );

        $this->assertFalse($collection->has('old'));
        $this->assertTrue($collection->has('foreign'));
        $this->assertTrue($collection->has('unknown'));
        $this->assertSame([SignalTypeConstants::RT_SYNC_DELETED], $daemon->workerServer->frameTypes());
    }

    /**
     * A set's key delimits the sweep, including an empty frame. The receiver retains another
     * origin's row and a row outside the set, and drops a carried row outside the declared set.
     *
     * @throws InvalidFormatException When the test rows cannot be built
     */
    public function testSetScopeSweepsItsSenderAndFiltersCarriedRows(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountSetCollection();
        $daemon->workerReads(DaemonManagerRtSyncPeerTestRtContext::SET_ROWS);
        $daemon->writeSetRow('swept', '42', 'old');
        $daemon->writeSetRow('foreign', '42', 'peer');
        $daemon->writeSetRow('unknown', '42', 'unknown');
        $daemon->writeSetRow('outside', '7', 'outside');
        $daemon->originMap()->note(
            self::REMOTE_NODE,
            DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
            ['swept', 'outside'],
        );
        $daemon->originMap()->note('node-c', DaemonManagerRtSyncPeerTestRtContext::SET_ROWS, ['foreign']);

        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
            [
                'new' => ['id' => 'new', 'ownerId' => '42', 'name' => 'new'],
                'wrong' => ['id' => 'wrong', 'ownerId' => '7', 'name' => 'wrong'],
            ],
            [],
            ['42'],
        );

        $this->assertFalse($collection->has('swept'));
        foreach (['foreign', 'unknown', 'outside', 'new'] as $id) {
            $this->assertTrue($collection->has($id));
        }
        $this->assertFalse($collection->has('wrong'));
        $this->assertSame(
            [SignalTypeConstants::RT_SYNC_DELETED, SignalTypeConstants::RT_SYNC_CREATED],
            $daemon->workerServer->frameTypes(),
        );
    }

    /**
     * A row in this node's claimed set survives a stale frame from another node, even when its
     * origin map still names that node during a claim transfer.
     *
     * @throws InvalidFormatException When the test row cannot be built
     */
    public function testAnEmptySetScopeKeepsThisNodesClaimedSet(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountSetCollection();
        $daemon->writeSetRow('own', '42', 'own');
        $daemon->originMap()->note(self::REMOTE_NODE, DaemonManagerRtSyncPeerTestRtContext::SET_ROWS, ['own']);
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );

        ob_start();
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::SET_ROWS, [], [], ['42']);
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has('own'));
        $this->assertSame([], $daemon->workerServer->frameTypes());
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * A row carried past the scope the frame declares is dropped, and this is the case that says
     * why: the two-owner refusal is asked of carried rows, so a row outside the scope is ignored.
     * Taken, it would let any frame overwrite a row this node owns by simply not naming it -
     * and would tell this node's workers to create it.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testAScopedSnapshotDoesNotReachPastItsOwnScope(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        ob_start();
        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            [
                '9' => ['id' => '9', 'name' => 'Grace'],
                self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'stolen'],
            ],
            ['9'],
        );
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has('9'), 'What the frame speaks for is applied');
        $this->assertSame(
            'Ada',
            $collection[self::ROW_ID]->name,
            'The row this node owns is untouched: the frame never claimed to speak for it',
        );
        $this->assertSame(
            [SignalTypeConstants::RT_SYNC_CREATED],
            $daemon->workerServer->frameTypes(),
            'And the workers hear about the scope alone',
        );
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * The two-owner refusal, asked of a scoped frame: a fleet member takes its neighbours' rows
     * and refuses a frame reaching for one of its own. Judging such a frame by the collection
     * would refuse every hand-over the fleet ever makes.
     */
    public function testAScopedSnapshotReachingForARowThisNodeOwnsIsRefused(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        ob_start();
        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Grace']],
            [self::ROW_ID],
        );
        $logged = (string)ob_get_clean();

        $this->assertFalse($collection->has(self::ROW_ID), 'Nobody hands this node the row it writes itself');
        $this->assertStringContainsString('truth sources on two nodes', $logged);
    }

    /**
     * And the same node takes a scoped frame about rows it never claimed - the ordinary case of
     * a fleet reconnecting, and what makes the convergence the ticket asks for possible at all.
     */
    public function testAScopedSnapshotAboutOtherRowsIsAcceptedWhereRowsAreOwned(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        ob_start();
        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            ['9' => ['id' => '9', 'name' => 'Grace']],
            ['9'],
        );
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has('9'));
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    /**
     * A node owning a set takes a scoped frame of another node's set, as the owner of named rows
     * takes one about other rows: the frames are judged as before, and the set speaks for none.
     */
    public function testAScopedSnapshotOfAnotherSetIsAcceptedWhereASetIsOwned(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountSetCollection();
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );

        ob_start();
        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
            ['b' => ['id' => 'b', 'ownerId' => '7', 'name' => 'Grace']],
            ['b'],
        );
        $logged = (string)ob_get_clean();

        $this->assertTrue($collection->has('b'));
        $this->assertStringNotContainsString('truth sources on two nodes', $logged);
    }

    public function testASnapshotForACollectionThisNodeOwnsIsRefused(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        ob_start();
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, ['9' => ['id' => '9', 'name' => 'Grace']]);
        $logged = (string)ob_get_clean();

        $this->assertFalse($collection->has('9'), 'Nobody replaces the collection this node is the source of');
        $this->assertStringContainsString('truth sources on two nodes', $logged);
    }

    /**
     * The exemption the burn gets is for deltas alone. A whole collection is only ever offered by
     * the node whose own agent owns it, so one arriving where an agent owns it too means two
     * agents on two nodes - the split itself, and the master's second half has nothing to do
     * with it. Handing this one over would drop every rotation the local agent has written.
     */
    public function testASnapshotOfTheRotationStoreIsRefusedWhereTheOwningAgentLives(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $rotations = $daemon->mountRotationStore();
        $daemon->noteOwnAgent('session_agent', [StateHilosSessionRotation::RT_COLLECTION]);

        ob_start();
        $daemon->receiveSnapshot(StateHilosSessionRotation::RT_COLLECTION, [
            self::TICKET => [
                StateHilosSessionRotation::ticket => self::TICKET,
                StateHilosSessionRotation::sessionToken => 'session-token',
                StateHilosSessionRotation::acceptKeysToDrop => [],
                StateHilosSessionRotation::expiresAtMs => 0.0,
            ],
        ]);
        $logged = (string)ob_get_clean();

        $this->assertFalse($rotations->has(self::TICKET), 'Nobody replaces the store an agent here writes');
        $this->assertStringContainsString('truth sources on two nodes', $logged);
    }

    /**
     * Only what this node owns is offered. Passing on a collection it merely holds a copy of
     * would make it a second source of somebody else's state — the defect, not the fix.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testANewlyLinkedNodeIsOfferedTheCollectionsThisNodeOwns(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame(
            [[
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
                'rows' => [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada']],
                'scopeKeys' => [],
                'scopeSetKeys' => [],
            ]],
            $daemon->mesh->snapshots,
            'The collection this node owns travels whole, rows and all, under no scope',
        );
    }

    /**
     * An owner of named rows hands over those rows and says so with the scope. Without this the
     * fleet never converged: nothing was handed over at all, delivery has no retries (HIL-183),
     * and everything written while a link was down stayed lost.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testAnOwnerOfNamedRowsHandsOverThoseRowsUnderTheirScope(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => '9', 'name' => 'Grace']));
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame(
            [[
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
                'rows' => [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada']],
                'scopeKeys' => [self::ROW_ID],
                'scopeSetKeys' => [],
            ]],
            $daemon->mesh->snapshots,
            'The neighbour\'s row is held here but is not this node\'s to hand over',
        );
    }

    /**
     * The rotation store is not handed over on a new link (P-084): a ticket lives for seconds
     * and is spent once, so the tickets outstanding before a node existed are of no use to it,
     * and the deltas bring it everything it can ever trade.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testTheRotationStoreIsNotHandedOverToANodeThatJustLinked(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $rotations = $daemon->mountRotationStore();
        $rotations->add(StateHilosSessionRotation::create(self::TICKET, 'session-token', [], 0.0));
        $daemon->noteOwnAgent('session_agent', [StateHilosSessionRotation::RT_COLLECTION]);

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame([], $daemon->mesh->snapshots);
    }

    /**
     * And it stays out of the hand-over on the scoped branch as well - the exclusion is about
     * the collection, not about the shape of the claim over it.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testTheRotationStoreIsNotHandedOverUnderAScopeEither(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $rotations = $daemon->mountRotationStore();
        $rotations->add(StateHilosSessionRotation::create(self::TICKET, 'session-token', [], 0.0));
        $daemon->noteOwnAgent(
            'session_agent',
            [StateHilosSessionRotation::RT_COLLECTION],
            [],
            [StateHilosSessionRotation::RT_COLLECTION => [self::TICKET]],
        );

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame([], $daemon->mesh->snapshots);
    }

    /**
     * A collection this node owns only partly is not offered at all. A snapshot claims to be the
     * whole collection, and a partial owner's copy is not: the rows only the other owner writes
     * may be missing from it, and handing that over as the collection would delete them on the
     * receiving node.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testACollectionOwnedOnlyPartlyIsNotHandedOverAsASnapshot(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->noteOwnAgent(
            'rooms_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
        );

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame([], $daemon->mesh->snapshots);
    }

    /**
     * An owner of named rows sends its full claim even when it holds no row. The empty row map
     * lets a neighbour sweep a row this owner deleted while the link was cut off.
     */
    public function testAnOwnerOfNamedRowsHoldingNoneOfThemOffersItsClaim(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame(
            [[
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
                'rows' => [],
                'scopeKeys' => [self::ROW_ID],
                'scopeSetKeys' => [],
            ]],
            $daemon->mesh->snapshots,
            'An empty row map still answers for the nonempty claim',
        );
    }

    /**
     * An owner of a set hands over the rows it holds under the set key (HIL-1116);
     * a row of another set held here is not its to hand over. Before this nothing
     * was handed over at all, and a node that missed the birth of a row of the set never learned
     * it.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testAnOwnerOfASetHandsOverTheRowsOfItsSetUnderTheirScope(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->writeSetRow('a', '42', 'Ada');
        $daemon->writeSetRow('b', '7', 'Grace');
        $daemon->writeSetRow('c', '42', 'Hedy');
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame(
            [[
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
                'rows' => [
                    'a' => ['id' => 'a', 'ownerId' => '42', 'name' => 'Ada'],
                    'c' => ['id' => 'c', 'ownerId' => '42', 'name' => 'Hedy'],
                ],
                'scopeKeys' => [],
                'scopeSetKeys' => ['42'],
            ]],
            $daemon->mesh->snapshots,
            'The row of set 7 is held here but is not this node\'s to hand over',
        );
    }

    /**
     * An owner of a set holding no row still answers for that set. The receiver can then sweep
     * rows this owner deleted without touching another set.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testAnOwnerOfASetHoldingNoRowOfItOffersItsSet(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->writeSetRow('b', '7', 'Grace');
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame([[
            'nodeId' => 'node-c',
            'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
            'rows' => [],
            'scopeKeys' => [],
            'scopeSetKeys' => ['42'],
        ]], $daemon->mesh->snapshots);
    }

    /**
     * A claim over a set short of an operation hands nothing over: another node writes the rows of
     * the set too, so this node's copy of them is not the whole truth.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testASetClaimShortOfAnOperationHandsOverNothing(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->writeSetRow('a', '42', 'Ada');
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame([], $daemon->mesh->snapshots);
    }

    /**
     * A whole claim beside the set hands the collection over whole, in one frame with no scope -
     * the set offered besides would offer the same rows under a second scope.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testASetIsNotHandedOverWhereTheWholeCollectionIsOwned(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->writeSetRow('a', '42', 'Ada');
        $daemon->writeSetRow('b', '7', 'Grace');
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS]);

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertCount(1, $daemon->mesh->snapshots);
        $this->assertSame(['a', 'b'], array_keys($daemon->mesh->snapshots[0]['rows']));
        $this->assertSame([], $daemon->mesh->snapshots[0]['scopeKeys']);
    }

    public function testANodeThatOwnsNothingOffersNothingToTheNodeItLinkedTo(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->sendOwnedSnapshots('node-c');

        $this->assertSame([], $daemon->mesh->snapshots);
    }

    /**
     * The other order, and the one a fleet meets every time it starts (HIL-589): the nodes are
     * already linked, and an OWNER appears afterwards. The hand-over hangs off the handshake, so
     * nothing would ask again - and the row's only CREATE may already have gone unannounced,
     * having been written in the same breath as the claim that lets this node announce it. Every
     * write after that is an UPDATE, which a node without the row drops.
     *
     * @throws AgentException When routing the loop pass fails
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testAClaimThatArrivesAfterTheLinkIsOfferedToTheNodesAlreadyLinked(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->mesh->linked = ['node-c'];
        $daemon->offerOnOwnershipChange();
        $this->assertSame([], $daemon->mesh->snapshots, 'A node that owns nothing offers nothing');

        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );
        $daemon->offerOnOwnershipChange();

        $this->assertSame(
            [[
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
                'rows' => [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada']],
                'scopeKeys' => [self::ROW_ID],
                'scopeSetKeys' => [],
            ]],
            $daemon->mesh->snapshots,
            'The rows it has just started owning go to the node it was already linked to',
        );
    }

    /**
     * A new claim sends an empty snapshot, then the first row moves the ownership signature
     * and offers a second frame carrying it. The claim and its first value are distinct facts.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testTheFirstRowIsOfferedAfterAnEmptyClaim(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = ['node-c'];
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );
        $daemon->offerOnOwnershipChange();
        $this->assertSame([], $daemon->mesh->snapshots[0]['rows']);
        $this->assertSame([self::ROW_ID], $daemon->mesh->snapshots[0]['scopeKeys']);

        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->offerOnOwnershipChange();

        $this->assertSame(
            [
            [
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
                'rows' => [],
                'scopeKeys' => [self::ROW_ID],
                'scopeSetKeys' => [],
            ], [
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
                'rows' => [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada']],
                'scopeKeys' => [self::ROW_ID],
                'scopeSetKeys' => [],
            ]],
            $daemon->mesh->snapshots,
            'The first row moves the ownership signature, and the offer it was waiting for goes out',
        );
    }

    /**
     * And nothing is offered while the ownership stands still, or a snapshot would follow every
     * delta - the deltas are what keeps a linked node current.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testOwnershipThatHasNotChangedOffersNothing(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->mesh->linked = ['node-c'];
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $daemon->offerOnOwnershipChange();
        $this->assertCount(1, $daemon->mesh->snapshots);

        $daemon->offerOnOwnershipChange();
        $daemon->offerOnOwnershipChange();

        $this->assertCount(1, $daemon->mesh->snapshots, 'The same ownership is offered once, not per pass');
    }

    public function testUnchangedOwnershipDoesNotReadEveryClaimedKeyOnEachPass(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->mesh->linked = ['node-c'];
        $daemon->noteOwnAgent('worker_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS], [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]]);
        $daemon->offerOnOwnershipChange();
        $reads = $collection->presenceReads;
        $daemon->offerOnOwnershipChange();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Grace']));
        $daemon->offerOnOwnershipChange();

        $this->assertSame($reads, $collection->presenceReads, 'An unchanged presence basis must not scan the claim keys again');
        $this->assertCount(1, $daemon->mesh->snapshots, 'Replacing a value under the same held key is not new ownership');
        $collection->remove(self::ROW_ID);
        $daemon->offerOnOwnershipChange();
        $this->assertCount(2, $daemon->mesh->snapshots);
        $this->assertSame([], $daemon->mesh->snapshots[1]['rows']);
        $this->assertSame([self::ROW_ID], $daemon->mesh->snapshots[1]['scopeKeys']);
    }

    public function testOwnershipPresenceIsRecheckedWhenTheRuntimeContextDisappears(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->mesh->linked = ['node-c'];
        $daemon->noteOwnAgent('worker_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS], [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]]);
        $daemon->offerOnOwnershipChange();
        $runtime = WeakReference::create(Hilos::$rt);
        Hilos::$rt = null;
        $this->assertNull($runtime->get(), 'The cached ownership basis must not retain a departed runtime context');
        $daemon->offerOnOwnershipChange();
        $this->assertCount(2, $daemon->mesh->snapshots);
        $this->assertSame([], $daemon->mesh->snapshots[1]['rows']);
        $this->assertSame([self::ROW_ID], $daemon->mesh->snapshots[1]['scopeKeys']);
    }

    public function testRebindingTheSameRuntimeContextInvalidatesItsOldMembershipBasis(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->mesh->linked = ['node-c'];
        $daemon->noteOwnAgent('worker_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS], [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]]);
        $daemon->offerOnOwnershipChange();
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
        $daemon->offerOnOwnershipChange();

        $this->assertCount(2, $daemon->mesh->snapshots);
        $this->assertSame([], $daemon->mesh->snapshots[1]['rows']);
        $this->assertSame([self::ROW_ID], $daemon->mesh->snapshots[1]['scopeKeys']);
    }

    /**
     * An agent over a set that starts after the link is offered to the nodes already linked: the
     * sets claimed here are part of the ownership signature.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testASetClaimThatArrivesAfterTheLinkIsOfferedToTheNodesAlreadyLinked(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->writeSetRow('a', '42', 'Ada');
        $daemon->mesh->linked = ['node-c'];
        $daemon->offerOnOwnershipChange();
        $this->assertSame([], $daemon->mesh->snapshots, 'A node that owns nothing offers nothing');

        $daemon->noteOwnAgent(

            'set_agent',

            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],

            [],

            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],

            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],

        );
        $daemon->offerOnOwnershipChange();

        $this->assertSame(
            [[
                'nodeId' => 'node-c',
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
                'rows' => ['a' => ['id' => 'a', 'ownerId' => '42', 'name' => 'Ada']],
                'scopeKeys' => [],
                'scopeSetKeys' => ['42'],
            ]],
            $daemon->mesh->snapshots,
        );
    }

    /**
     * The birth of a row of a set does not move the signature, unlike the first row under a named
     * key: a row of a set is born by ordinary work, and an offer per birth would be a snapshot of
     * the set per write. Every moment a neighbour could miss a birth is a hand-over of its own.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testTheBirthOfARowOfASetOffersNothing(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->writeSetRow('a', '42', 'Ada');
        $daemon->mesh->linked = ['node-c'];
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );
        $daemon->offerOnOwnershipChange();
        $this->assertCount(1, $daemon->mesh->snapshots);

        $daemon->writeSetRow('c', '42', 'Hedy');
        $daemon->offerOnOwnershipChange();

        $this->assertCount(1, $daemon->mesh->snapshots, 'A row born into the set is carried by its delta');
    }

    /**
     * A join is not a link. On a mesh of three this node hears of the third from the second and
     * marks it a member at once, with nothing to send over yet; the handshake that finally opens
     * the link merges no membership change and so asks nothing again. Hanging the hand-over off
     * the membership hook is how two nodes end up permanently without each other's collections.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testAMembershipJoinAloneHandsOverNothing(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $daemon->nodeJoined('node-c');

        $this->assertSame([], $daemon->mesh->snapshots, 'The link the handshake opens is what carries this');
    }

    /**
     * Where a replica came from is written down as it is applied (HIL-711).
     *
     * Nothing else can say it afterwards: the row goes into the same collection as everything
     * else, and by the time a link drops, the frame that knew its origin is long gone. This is
     * the whole basis of telling a frozen copy from a current one.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaIsRememberedAsHavingComeFromTheNodeThatSentIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $this->assertSame(
            self::REMOTE_NODE,
            $daemon->originMap()->nodeOfRow(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
        );
    }

    /**
     * A deleted row has no origin left to remember. Kept, it would freeze on the next dropped
     * link a row that no longer exists — and the collection would report itself frozen over it.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAReplicaDeletedByItsOwnerIsForgotten(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $daemon->receive($daemon->rtSyncDeleted());

        $this->assertNull(
            $daemon->originMap()->nodeOfRow(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
        );
    }

    /**
     * The fleet case (HIL-589), and the reason the mark is per row rather than per collection:
     * one collection has several remote owners at once, so losing one of them must freeze its
     * rows and leave every other row of the same collection current.
     *
     * @throws InvalidArgumentException When the signal name is empty
     * @throws InvalidFormatException When the local row is not one the state can be built from
     */
    public function testALostLinkFreezesThatNodesRowsAndNothingElse(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->receiveFrom('node-c', $daemon->rtSyncCreated('Ada', self::NEIGHBOUR_ROW_ID));
        $daemon->writeOwnRow(self::OWN_ROW_ID, 'Hedy');

        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $this->assertSame(
            self::FROZE_AT,
            RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
        );
        $this->assertNull(
            RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::NEIGHBOUR_ROW_ID),
            'A neighbour still linked keeps its rows current',
        );
        $this->assertNull(
            RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::OWN_ROW_ID),
            'A row this node wrote itself has no link that could stop it being current',
        );
    }

    public function testExactLossIsVisibleAtTheTailBeforeItsPhysicalMark(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $tail = 'last-original-replica';
        for ($offset = 0; $offset < RtWorkBudget::DEFAULT_STEPS; ++$offset) {
            $daemon->originMap()->note(self::REMOTE_NODE, $collection, ['replica-' . $offset]);
        }
        $daemon->originMap()->note(self::REMOTE_NODE, $collection, [$tail]);
        $before = RtStaleness::cut($collection);
        $session = $daemon->mesh->session(self::REMOTE_NODE);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT, $session);

            self::assertSame(self::FROZE_AT, RtStaleness::staleSince($collection, $tail));
            self::assertSame(self::FROZE_AT, RtStaleness::cut($collection)->since($tail));
            self::assertNull($before->since($tail));
            $backing = new ReflectionProperty(RtStaleness::class, 'frozen')->getValue();
            self::assertNull(($backing[$collection] ?? null)?->current($tail));
            self::assertFalse($session->rtReplicasFrozen);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    public function testEarlyReplicaCutsSurviveLaterConfirmationsAndTheNextExactLoss(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $first = $daemon->mesh->session(self::REMOTE_NODE);
        $second = new PeerNodeSession($daemon->peerServer, self::REMOTE_NODE, '0000000000000002', 'test-start', static fn () => null);
        for ($offset = 0; $offset < RtWorkBudget::DEFAULT_STEPS; ++$offset) {
            $daemon->originMap()->note(self::REMOTE_NODE, $collection, ['replica-' . $offset]);
        }
        $daemon->receive($daemon->rtSyncCreated('before the first end'));
        $daemon->receive($daemon->rtSyncCreated('from the original owner', self::NEIGHBOUR_ROW_ID));
        $receipt = $daemon->captureRtSyncReceipt(self::REMOTE_NODE);
        $worker = $daemon->workerServer->worker();
        $worker->forgetFrames();
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $confirmation = $daemon->getAgentManagerDaemon()->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT, $first);
            $firstCut = RtStaleness::cut($collection);
            self::assertTrue($confirmation->isAwaited($collection));
            self::assertSame([], $worker->stalenessFrames());
            $apply = new ReflectionMethod(DaemonManager::class, 'directSignalDispatch')->invoke($daemon, null);
            $late = $daemon->rtSyncCreated('arrived before the loss', 'late');
            $daemon->applyRemoteRtSync(self::REMOTE_NODE, SignalTypeConstants::RT_SYNC_CREATED, $late, receipt: $receipt, origin: $apply);
            $fresh = $daemon->rtSyncCreated('new confirmation from the same origin');
            $daemon->applyRemoteRtSync(
                self::REMOTE_NODE, SignalTypeConstants::RT_SYNC_CREATED, $fresh,
                receipt: $daemon->captureRtSyncReceipt(self::REMOTE_NODE), origin: $apply,
            );
            $moved = $daemon->rtSyncCreated('new owner', self::NEIGHBOUR_ROW_ID);
            $daemon->applyRemoteRtSync('node-c', SignalTypeConstants::RT_SYNC_CREATED, $moved, origin: $apply);
            $freshCut = RtStaleness::cut($collection);
            self::assertSame(self::FROZE_AT, RtStaleness::staleSince($collection, 'late'));
            self::assertNull(RtStaleness::staleSince($collection, self::ROW_ID));
            self::assertNull(RtStaleness::staleSince($collection, self::NEIGHBOUR_ROW_ID));
            self::assertSame(self::FROZE_AT, $firstCut->since(self::ROW_ID));
            self::assertSame(self::FROZE_AT, $firstCut->since(self::NEIGHBOUR_ROW_ID));
            self::assertNull($firstCut->since('late'));

            $secondAt = self::FROZE_AT + 1.0;
            $daemon->noteNodeUnreachable(self::REMOTE_NODE, $secondAt, $second);
            $secondCut = RtStaleness::cut($collection);
            self::assertSame($secondAt, RtStaleness::staleSince($collection, self::ROW_ID));
            self::assertNull(RtStaleness::staleSince($collection, self::NEIGHBOUR_ROW_ID));
            self::assertNull($freshCut->since(self::ROW_ID));

            $daemon->applyRemoteRtSync(self::REMOTE_NODE, SignalTypeConstants::RT_SYNC_CREATED, $fresh, origin: $apply);
            for ($step = 0; $step < RtWorkBudget::DEFAULT_STEPS && $confirmation->isAwaited($collection); ++$step) {
                $daemon->dispatch();
            }
            self::assertTrue($first->rtReplicasFrozen);
            self::assertTrue($second->rtReplicasFrozen);
            self::assertFalse($confirmation->isAwaited($collection));
            self::assertNull(RtStaleness::staleSince($collection, self::ROW_ID));
            self::assertNull(RtStaleness::staleSince($collection, self::NEIGHBOUR_ROW_ID));
            self::assertSame('node-c', $daemon->originMap()->nodeOfRow($collection, self::NEIGHBOUR_ROW_ID));
            self::assertSame(self::FROZE_AT, $firstCut->since(self::ROW_ID));
            self::assertSame($secondAt, $secondCut->since(self::ROW_ID));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    public function testAConfirmationHereCannotSettleARefusedFreezeBeforeTheWorkerThaws(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $worker = $daemon->workerServer->worker();
        $daemon->receive($daemon->rtSyncCreated('before the loss'));
        $worker->forgetFrames();
        $session = $daemon->mesh->session(self::REMOTE_NODE);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $worker->beforeFreeze = static function (): void {
                throw new LogicException('Could not write the freeze');
            };
            try {
                $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT, $session);
                self::fail('Both initial freeze visits should be refused');
            } catch (LogicException $refusal) {
                self::assertSame('Could not write the freeze', $refusal->getMessage());
            }
            $worker->rtSyncStream()->reserveFreezeTurn(static fn (): bool => false, static fn (): bool => true);
            $fresh = $daemon->rtSyncCreated('confirmed here while the worker is waiting');
            $apply = new ReflectionMethod(DaemonManager::class, 'directSignalDispatch')->invoke($daemon, null);
            $daemon->applyRemoteRtSync(self::REMOTE_NODE, SignalTypeConstants::RT_SYNC_CREATED, $fresh, origin: $apply);
            self::assertNull(RtStaleness::staleSince($collection, self::ROW_ID));
            self::assertSame([], $worker->stalenessFrames());
            self::assertFalse($session->rtReplicasFrozen);

            $worker->beforeFreeze = null;
            new ReflectionMethod(DaemonManager::class, 'queueRtReplicaFreezeRetry')->invoke($daemon);
            $daemon->dispatch();
            self::assertSame([self::FROZE_AT], array_column($worker->stalenessFrames(), WorkerRtStalenessMessageDTO::FIELD_SINCE));
            self::assertTrue($session->rtReplicasFrozen);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    /**
     * A frame about a frozen row IS freshness, whoever sends it — which is the case a node dying
     * for good produces: the leader re-places its fleet agents onto another node, that node
     * writes the SAME row ids, and its deltas arrive here. Nothing else would ever lift the mark,
     * because the two cues that do are a handshake with the node that is gone and a hand-over of
     * its rows.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testADeltaFromTheNodeThatTookTheRowOverMakesItCurrentAgain(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $daemon->receiveFrom('node-c', $daemon->rtSyncCreated('Ada'));

        $this->assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
        $this->assertSame(
            'node-c',
            $daemon->originMap()->nodeOfRow(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
        );
    }

    /**
     * And a row its owner deleted takes its mark with it. Left behind, the mark would sit on a
     * row that no longer exists — with its origin forgotten, no later event could reach it, and
     * the collection would report itself frozen over a row nobody can see.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testADeletedRowTakesItsFrozenMarkWithIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $daemon->receiveFrom('node-c', $daemon->rtSyncDeleted());

        $this->assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS));
    }

    /**
     * The link coming back does not confirm that a replica still exists. It remains stale until
     * a snapshot, delta, or holder offer confirms it.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testALinkComingBackLeavesThatNodesRowsFrozenUntilConfirmed(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $daemon->noteNodeReachable(self::REMOTE_NODE);

        $this->assertSame(
            self::FROZE_AT,
            RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
        );
    }

    /**
     * The workers keep their own copy, so a freeze the master kept to itself would leave every
     * page on this node reading a frozen row as current. The frame rides the interest filter
     * with the rows themselves (HIL-717) — a worker that does not read the collection has
     * nothing to apply it to.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheWorkersAreToldWhichRowsFroze(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->workerServer->forgetFrames();

        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $this->assertSame([WorkerConstants::MESSAGE_RT_STALENESS], $daemon->workerServer->frameTypes());
    }

    /**
     * A worker that reads nothing of the collection is written nothing about it, for the reason
     * it is written no delta about it: it holds no copy the frame could be applied to.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAWorkerThatDoesNotReadTheCollectionIsNotToldItFroze(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->workerReads(StateHilosSessionRotation::RT_COLLECTION);
        $daemon->workerServer->forgetFrames();

        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $this->assertSame([], $daemon->workerServer->frameTypes());
    }

    /**
     * The row of the node that went away freezes beside the replicas, and this is the half of
     * the mark nothing else would ever put there (HIL-876). The cluster router is node-local:
     * this master writes every row of it out of its own registry observation, so no origin map
     * mentions the departing node - while the node is exactly what can no longer be heard from,
     * and every batch it last reported is exactly as old as the link is broken.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testALostLinkFreezesTheRouterRowOfTheNodeThatWentAway(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $this->assertSame(
            self::FROZE_AT,
            RtStaleness::staleSince(StateHilosClusterNode::RT_COLLECTION, self::REMOTE_NODE),
        );
        $this->assertNull(
            RtStaleness::staleSince(StateHilosClusterNode::RT_COLLECTION, 'node-c'),
            'A node still linked is still being heard from',
        );
        $this->assertNull(
            RtStaleness::staleSince(StateHilosClusterNode::RT_COLLECTION, self::LOCAL_NODE),
            'This node never stops hearing itself',
        );
    }

    /**
     * And the link coming back thaws it, on the same cue that thaws the replicas: one event
     * each way, no expiry and no poll.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheLinkComingBackThawsTheRouterRowOfThatNode(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $daemon->noteNodeReachable(self::REMOTE_NODE);

        $this->assertNull(RtStaleness::staleSince(StateHilosClusterNode::RT_COLLECTION, self::REMOTE_NODE));
    }

    #[TestWith([4, false])]
    #[TestWith([128, false])]
    #[TestWith([4, true])]
    #[TestWith([128, true])]
    public function testAWorkerAdmissionCapturesItsLossTailBeforeVisitingTheOriginalSlot(int $losses, bool $credit): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $stream = $daemon->workerServer->worker()->rtSyncStream();
        if ($credit) {
            $stream->send($daemon->rtSyncCreated('before the loss tail')->data);
            while ($stream->pump(new RtWorkBudget())) {
            }
        }
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            for ($position = 0; $position < $losses; ++$position) {
                $nodeId = 'losing-' . $position;
                for ($row = 0; $row < RtWorkBudget::DEFAULT_STEPS; ++$row) {
                    $daemon->originMap()->note($nodeId, $collection, ["replica-{$position}-{$row}"]);
                }
                $daemon->noteNodeUnreachable($nodeId, self::FROZE_AT, $daemon->mesh->session($nodeId));
            }
            $departures = new ReflectionProperty(DaemonManager::class, 'rtReplicaPreparing')->getValue($daemon);
            self::assertCount($losses, $departures);
            $preparedWorkers = static fn (): int => array_sum(array_map(static fn ($departure): int => count($departure->workers), $departures));
            self::assertSame(0, $preparedWorkers());
            if ($credit) {
                $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Applied));
            } else {
                $stream->send($daemon->rtSyncCreated('after the loss tail')->data);
            }
            self::assertSame(0, $preparedWorkers(), 'The admission keeps its original revision without visiting any loss');
            self::assertTrue($stream->pump(new RtWorkBudget(1)));
            self::assertSame(1, $preparedWorkers(), 'One structural step visits one original loss');
            self::assertSame(1, $stream->outgoingRevision());
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    public function testARejoinBeforeTheOriginalWorkerVisitKeepsTheRouterRowFresh(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        Hilos::$rt->mountFeatureRuntime([]);
        $router = StateHilosClusterNode::RT_COLLECTION;
        $daemon->workerReads($router);
        $worker = $daemon->workerServer->worker();
        $daemon->dispatch();
        $worker->rtSyncStream();
        $worker->forgetFrames();
        $origins = $daemon->originMap();
        for ($offset = 0; $offset < RtWorkBudget::DEFAULT_STEPS; ++$offset) {
            $origins->note(self::REMOTE_NODE, DaemonManagerRtSyncPeerTestRtContext::ROWS, ['replica-' . $offset]);
        }
        $origins->note(self::REMOTE_NODE, $router, [self::REMOTE_NODE]);
        $session = $daemon->mesh->session(self::REMOTE_NODE);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT, $session);
            self::assertFalse($session->rtReplicasFrozen);
            self::assertSame(self::FROZE_AT, RtStaleness::staleSince($router, self::REMOTE_NODE));
            self::assertSame([], $worker->stalenessFrames());

            $daemon->noteNodeReachable(self::REMOTE_NODE);
            self::assertNull(RtStaleness::staleSince($router, self::REMOTE_NODE));
            self::assertSame([null], array_column($worker->stalenessFrames(), WorkerRtStalenessMessageDTO::FIELD_SINCE));
            for ($pass = 0; $pass < RtWorkBudget::DEFAULT_STEPS && !$session->rtReplicasFrozen; ++$pass) {
                $daemon->dispatch();
            }
            self::assertTrue($session->rtReplicasFrozen);
            self::assertSame([null], array_column($worker->stalenessFrames(), WorkerRtStalenessMessageDTO::FIELD_SINCE));
            self::assertNull(RtStaleness::staleSince($router, self::REMOTE_NODE));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    /**
     * Publishing the lost node as offline is a local write about an unreachable subject;
     * only its handshake may thaw the router row and the workers reading it (HIL-1694).
     */
    public function testPublishingANodeOfflineKeepsItsRouterRowStaleUntilTheLinkReturns(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        Hilos::$rt->mountFeatureRuntime([]);
        $daemon->workerReads(StateHilosClusterNode::RT_COLLECTION);
        $worker = $daemon->workerServer->getClients()[0];
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestWorkerClient::class, $worker);
        RtTruthSourceRegistry::registerDaemon(StateHilosClusterNode::RT_COLLECTION);

        try {
            Hilos::$rt->hilosClusterNodes->actions->publish(
                self::REMOTE_NODE,
                'Node ' . self::REMOTE_NODE,
                NodeRole::Master->value,
                [],
                null,
                true,
                self::FROZE_AT,
            );
            $daemon->dispatch();
            $daemon->workerServer->forgetFrames();

            $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
            $this->assertSame(
                self::FROZE_AT,
                RtStaleness::staleSince(StateHilosClusterNode::RT_COLLECTION, self::REMOTE_NODE),
            );
            $this->assertSame(
                [(new WorkerRtStalenessMessageDTO(StateHilosClusterNode::RT_COLLECTION, [self::REMOTE_NODE], self::FROZE_AT))->toArray()],
                $worker->stalenessFrames(),
            );

            Hilos::$rt->hilosClusterNodes->actions->publish(
                self::REMOTE_NODE,
                'Node ' . self::REMOTE_NODE,
                NodeRole::Master->value,
                [],
                null,
                false,
                self::FROZE_AT,
            );
            $daemon->dispatch();

            $this->assertFalse(Hilos::$rt->hilosClusterNodes[self::REMOTE_NODE]->online);
            $this->assertSame(
                self::FROZE_AT,
                RtStaleness::staleSince(StateHilosClusterNode::RT_COLLECTION, self::REMOTE_NODE),
            );
            $this->assertSame(
                [WorkerConstants::MESSAGE_RT_STALENESS, SignalTypeConstants::RT_SYNC_UPDATED],
                $worker->frameTypes(),
                'The offline publication reaches the reader without a thaw frame',
            );
            $this->assertSame(
                [(new WorkerRtStalenessMessageDTO(StateHilosClusterNode::RT_COLLECTION, [self::REMOTE_NODE], self::FROZE_AT))->toArray()],
                $worker->stalenessFrames(),
            );
            $daemon->workerServer->forgetFrames();

            $daemon->noteNodeReachable(self::REMOTE_NODE);

            $this->assertNull(RtStaleness::staleSince(StateHilosClusterNode::RT_COLLECTION, self::REMOTE_NODE));
            $this->assertSame(
                [(new WorkerRtStalenessMessageDTO(StateHilosClusterNode::RT_COLLECTION, [self::REMOTE_NODE], null))->toArray()],
                $worker->stalenessFrames(),
            );
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(StateHilosClusterNode::RT_COLLECTION);
        }
    }

    /**
     * A local write takes the row over from its former origin; another loss of that origin
     * must neither freeze the row again nor tell a reader worker that it froze (HIL-1694).
     *
     * @param string $signalType Local row mutation to dispatch
     */
    #[TestWith([SignalTypeConstants::RT_SYNC_CREATED])]
    #[TestWith([SignalTypeConstants::RT_SYNC_UPDATED])]
    #[TestWith([SignalTypeConstants::RT_SYNC_DELETED])]
    public function testARowThisNodeWritesItselfStopsBeingStale(string $signalType): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $this->assertSame(
            self::FROZE_AT,
            RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
        );
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );
        $daemon->workerServer->forgetFrames();

        $signal = match ($signalType) {
            SignalTypeConstants::RT_SYNC_CREATED => $daemon->rtSyncCreated('Ada'),
            SignalTypeConstants::RT_SYNC_UPDATED => new SignalDTO(
                new SignalSource(SignalSource::RT),
                new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                new SignalName(SignalConstants::RT_SYNC_UPDATED),
                new RtSyncUpdatedSignalData(
                    DaemonManagerRtSyncPeerTestRtContext::ROWS,
                    self::ROW_ID,
                    [DaemonManagerRtSyncPeerTestState::name => 'Ada'],
                ),
            ),
            SignalTypeConstants::RT_SYNC_DELETED => $daemon->rtSyncDeleted(),
        };
        Hilos::$sr->queueSignal(
            signalSource: $signal->signalSource,
            signalType: $signal->signalType,
            signalName: $signal->signalName,
            signalData: $signal->data,
        );
        $daemon->dispatch();

        $this->assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
        $this->assertNull($daemon->originMap()->nodeOfRow(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
        $this->assertSame($signalType, $daemon->mesh->singleAnnouncement()->signalType);
        $worker = $daemon->workerServer->getClients()[0];
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestWorkerClient::class, $worker);
        $this->assertSame(
            [(new WorkerRtStalenessMessageDTO(DaemonManagerRtSyncPeerTestRtContext::ROWS, [self::ROW_ID], null))->toArray()],
            $worker->stalenessFrames(),
        );
        $daemon->workerServer->forgetFrames();

        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $this->assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
        $this->assertSame([], $daemon->workerServer->frameTypes());
    }

    /**
     * The router row travels to the workers as its own frame, because a frame is per collection
     * and this one belongs to no origin map: a worker reading both is told about both.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAWorkerReadingTheClusterRouterIsToldItsRowFroze(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->workerReads(DaemonManagerRtSyncPeerTestRtContext::ROWS, StateHilosClusterNode::RT_COLLECTION);
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->workerServer->forgetFrames();

        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $this->assertSame(
            [DaemonManagerRtSyncPeerTestRtContext::ROWS, StateHilosClusterNode::RT_COLLECTION],
            $daemon->workerServer->frozenCollections(),
        );
    }

    /**
     * A worker that does not read the router is told nothing about it, on the same interest
     * filter every other frame rides - most workers hold no copy of it.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAWorkerNotReadingTheClusterRouterIsToldNothingAboutIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->workerServer->forgetFrames();

        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $this->assertSame(
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            $daemon->workerServer->frozenCollections(),
        );
    }

    /**
     * A handshake does not lift a replica's mark. A snapshot confirming it does, and repeating
     * that confirmation does not send a second lift to the workers.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testTheWorkersAreToldOfTheLiftOnlyWhenSomethingHadFrozen(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $daemon->workerServer->forgetFrames();

        $daemon->noteNodeReachable(self::REMOTE_NODE);
        $daemon->noteNodeReachable(self::REMOTE_NODE);
        $this->assertSame([], $daemon->workerServer->frameTypes());

        $rows = [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Grace']];
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, $rows, [self::ROW_ID]);
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, $rows, [self::ROW_ID]);

        $this->assertSame(1, count(array_filter(
            $daemon->workerServer->frameTypes(),
            static fn (string $type): bool => $type === WorkerConstants::MESSAGE_RT_STALENESS,
        )));
    }

    /**
     * The second cue, and the reason the mark needs no expiry of its own (Design D8): a scoped
     * snapshot IS the owner's current answer about the rows it names, so applying one makes them
     * fresh by that very act.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAScopedSnapshotMakesTheRowsItCarriesCurrentAgain(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);

        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            [self::ROW_ID => [
                DaemonManagerRtSyncPeerTestState::id => self::ROW_ID,
                DaemonManagerRtSyncPeerTestState::name => 'Grace',
            ]],
            [self::ROW_ID],
        );

        $this->assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
    }

    /**
     * Builds the DB fact the two negative cases here offer where an RT one is expected.
     *
     * @return SignalDTO Signal announcing a created database row
     * @throws InvalidArgumentException When the signal name is empty
     */
    private function dbSyncCreated(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::DB),
            new SignalType(SignalTypeConstants::DB_SYNC_CREATED),
            new SignalName(SignalConstants::DB_SYNC_CREATED),
            new DbSyncCreatedSignalData('users', self::ROW_ID, ['id' => self::ROW_ID]),
        );
    }

    /**
     * The whole point of the leaf (HIL-823): a collection this node's workers read and this node
     * holds no row of is what the mesh is asked about. Nobody handed it over, because in the
     * window this covers nobody owns it - and every neighbour holds it in full.
     */
    public function testACollectionReadHereAndHeldNowhereHereIsAskedAbout(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->announceInterest();

        $daemon->askForMissing();

        $this->assertSame([[DaemonManagerRtSyncPeerTestRtContext::ROWS]], $daemon->mesh->snapshotQueries);
    }

    /**
     * A collection this node already holds a row of is not missing, whoever wrote that row.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testACollectionThisNodeAlreadyHoldsARowOfIsNotAskedAbout(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->writeOwnRow(self::ROW_ID, 'Ada');
        $daemon->announceInterest();
        $row = $collection->get(self::ROW_ID);
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestState::class, $row);
        $serializations = $row->serializations;

        $daemon->askForMissing();

        $this->assertSame([], $daemon->mesh->snapshotQueries);
        $this->assertSame($serializations, $row->serializations, 'Presence must not build any row payload');
    }

    /**
     * A collection nothing here reads is not asked about: the copy would arrive where nothing
     * shows it, and it would be the last thing this node ever heard of it, since deltas go only
     * to readers.
     */
    public function testACollectionNoWorkerHereReadsIsNotAskedAbout(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->workerReads(StateHilosSessionRotation::RT_COLLECTION);
        $daemon->announceInterest();

        $daemon->askForMissing();

        $this->assertSame([], $daemon->mesh->snapshotQueries);
    }

    /**
     * The owner of a whole collection has no truth above its own, so an empty one is its answer
     * rather than a gap in it.
     */
    public function testTheOwnerOfAWholeCollectionAsksNobodyAboutIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $daemon->announceInterest();

        $daemon->askForMissing();

        $this->assertSame([], $daemon->mesh->snapshotQueries);
    }

    /**
     * A member of a fleet owns some rows of the collection and no claim at all on the rest, so
     * it asks about it like anybody else - and it is the very node this leaf is written for.
     */
    public function testAMemberOfAFleetAsksAboutTheCollectionItOwnsRowsOf(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );
        $daemon->announceInterest();

        $daemon->askForMissing();

        $this->assertSame([[DaemonManagerRtSyncPeerTestRtContext::ROWS]], $daemon->mesh->snapshotQueries);
    }

    /**
     * The rotation store is left out of the request by the same predicate that leaves it out of
     * the hand-over (P-084): a ticket lives for seconds, and the ones outstanding before this
     * node came up are of no use to it.
     */
    public function testTheRotationStoreIsNotAskedAbout(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountRotationStore();
        $daemon->workerReads(StateHilosSessionRotation::RT_COLLECTION);
        $daemon->announceInterest();

        $daemon->askForMissing();

        $this->assertSame([], $daemon->mesh->snapshotQueries);
    }

    /**
     * The tick step hangs off a MOVE of this node's reader interest and never off the state
     * itself. An empty collection is an ordinary thing to read, so a step that looked only at
     * what is missing would broadcast a query every pass for as long as it stayed empty.
     */
    public function testAPassOnWhichNothingMovedAsksNothing(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->announceInterest();
        $daemon->askForMissing();

        $daemon->announceInterest();
        $daemon->askForMissing();

        $this->assertSame(
            [[DaemonManagerRtSyncPeerTestRtContext::ROWS]],
            $daemon->mesh->snapshotQueries,
            'The union did not move, so the question was not asked again',
        );
    }

    /**
     * The handshake asks the peer it just linked to, and asks it the same list.
     */
    public function testACompletedHandshakeAsksThatPeerForWhatIsMissing(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->askOnHandshake('node-c');

        $this->assertSame(
            [['nodeId' => 'node-c', 'collectionKeys' => [DaemonManagerRtSyncPeerTestRtContext::ROWS]]],
            $daemon->mesh->snapshotQueriesByNode,
        );
    }

    public function testRetainedSnapshotQueriesUseOriginalReaderValuesAndPublishOnlyTheWholeUnion(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $names = [];
        for ($index = 0; $index < 8192; $index++) {
            $names[] = 'missing-' . $index;
        }
        $daemon->workerReads(...$names);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $daemon->announceInterest();
            $daemon->askForMissing();
            $daemon->askOnHandshake('node-c');
            $daemon->workerReads('future');
            $daemon->workerLinkClosed(DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX);
            $daemon->workerReads('rejoined');
            $daemon->askOnHandshake('node-c');
            self::assertSame([], $daemon->mesh->snapshotQueries);
            self::assertSame([], $daemon->mesh->snapshotQueriesByNode);
            $daemon->dispatch();
            self::assertSame([], $daemon->mesh->snapshotQueries, 'A portion cannot publish an incomplete union');
            self::assertSame([], $daemon->mesh->snapshotQueriesByNode);
            for ($portion = 0; $portion < 1024; $portion++) {
                $daemon->dispatch();
            }
            self::assertSame([$names], $daemon->mesh->snapshotQueries);
            self::assertSame([
                ['nodeId' => 'node-c', 'collectionKeys' => $names],
                ['nodeId' => 'node-c', 'collectionKeys' => ['rejoined']],
            ], $daemon->mesh->snapshotQueriesByNode);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($daemon);
            $loop->close();
        }
    }

    /**
     * The leaf's other half: a node that owns nothing of the collection answers anyway, because
     * the request is what opens that right. Today nothing at all goes back from here.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAHolderThatOwnsNothingStillAnswersTheRequest(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $this->assertSame(
            [[
                'nodeId' => 'node-c',
                'originNodeId' => self::REMOTE_NODE,
                'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
                'rows' => [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Grace']],
            ]],
            $daemon->mesh->replicaOffers,
        );
    }

    /**
     * One frame per node that WROTE the rows, since staleness is marked by that name: an answer
     * signed by the holder would freeze live rows and leave a dead owner's rows looking current.
     *
     * @throws InvalidArgumentException When the signal name is empty
     * @throws InvalidFormatException When the local row is not one the state can be built from
     */
    public function testTheAnswerIsSplitByTheNodeThatWroteTheRows(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->receiveFrom('node-d', $daemon->rtSyncCreated('Ada', self::NEIGHBOUR_ROW_ID));
        $daemon->writeOwnRow(self::OWN_ROW_ID, 'Hedy');
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::OWN_ROW_ID]],
        );

        $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $this->assertSame(
            [[self::OWN_ROW_ID], [self::ROW_ID], [self::NEIGHBOUR_ROW_ID]],
            array_map(
                static fn(array $offer): array => array_map(strval(...), array_keys($offer['rows'])),
                $daemon->mesh->replicaOffers,
            ),
            'This node\'s own rows first and unnamed, then one frame per remote writer',
        );
        $this->assertSame(
            [null, self::REMOTE_NODE, 'node-d'],
            array_column($daemon->mesh->replicaOffers, 'originNodeId'),
        );
    }

    /**
     * A node whose id reads as a number is answered like any other. The rows are grouped by
     * origin in an array, and PHP stores a digit-like key as an int - so without a cast back the
     * send is handed an int where it declares a string, and this node logs a TypeError and drops
     * the whole answer over a neighbour whose only fault is a numeric name.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testANeighbourWhoseIdIsANumberIsNamedInTheAnswer(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receiveFrom('3', $daemon->rtSyncCreated('Grace'));

        $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $this->assertSame(['3'], array_column($daemon->mesh->replicaOffers, 'originNodeId'));
    }

    /**
     * A holder with none of its own rows of the collection says nothing under its own name, and
     * says it here rather than leaning on the transport to drop an empty frame a layer down.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAHolderWithNoRowsOfItsOwnSendsNoFrameUnderItsOwnName(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Grace'));

        $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $this->assertSame([self::REMOTE_NODE], array_column($daemon->mesh->replicaOffers, 'originNodeId'));
    }

    public function testRetainedReplicaAnswersKeepEarlierSourceWritesAndDelayLaterOnes(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        for ($id = 0; $id < 256; $id++) {
            $daemon->receiveFrom($id % 2 === 0 ? self::REMOTE_NODE : '3', $daemon->rtSyncCreated('before', (string)$id));
        }
        $lastSerializations = $states->get('255')->serializations;
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
            $this->assertSame([], $daemon->mesh->replicaOffers, 'A partial row build sends no origin frame');
            $this->assertSame($lastSerializations, $states->get('255')->serializations, 'The first portion cannot serialize the whole collection');
            $daemon->receive($daemon->rtSyncDeleted('0'));
            $daemon->receive($daemon->rtSyncCreated('after', 'earlier-than-query'));
            $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
            $this->assertNotNull($states->get('0'), 'The later delete stays behind the original answer');
            $this->assertNull($states->get('earlier-than-query'));
            for ($portion = 0; $portion < 160; $portion++) {
                $daemon->dispatch();
            }
            $this->assertSame([self::REMOTE_NODE, '3', '3', self::REMOTE_NODE],
                array_column($daemon->mesh->replicaOffers, 'originNodeId'));
            $first = $daemon->mesh->replicaOffers[0]['rows'];
            $second = $daemon->mesh->replicaOffers[3]['rows'];
            $this->assertCount(128, $first);
            $this->assertCount(128, $second);
            $this->assertArrayHasKey('0', $first);
            $this->assertArrayNotHasKey('earlier-than-query', $first);
            $this->assertArrayNotHasKey('0', $second);
            $this->assertSame(['id' => 'earlier-than-query', 'name' => 'after'], $second['earlier-than-query']);
            $this->assertNull($states->get('0'));
            $this->assertSame('after', $states->get('earlier-than-query')->name);
            $this->assertSame($lastSerializations, $states->get('255')->serializations, 'Both answers read the cut, not the row');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($daemon);
            $loop->close();
        }
    }

    public function testRetainedOwnerHandOverPublishesOnlyWholeSnapshotsInTheSourceFifo(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        for ($id = 0; $id < 256; $id++) {
            $daemon->writeOwnRow((string)$id, 'before');
        }
        $daemon->noteOwnAgent('owner', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $serializations = $states->get('255')->serializations;
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            // Older work holds the head of the FIFO, so both hand-overs and the delete between them
            // wait their turn behind it, in the order they came.
            SignalDispatcherFixture::queue($daemon, static function (): Generator {
                yield;
                for ($step = 0; $step < 512; $step++) {
                    yield;
                }
            });
            $daemon->sendOwnedSnapshots('node-c');
            $this->assertSame([], $daemon->mesh->snapshots);
            $this->assertSame($serializations, $states->get('255')->serializations);
            $daemon->applyRemoteRtSync(self::REMOTE_NODE, SignalTypeConstants::RT_SYNC_DELETED, $daemon->rtSyncDeleted('0'), true);
            $daemon->sendOwnedSnapshots('node-c');
            $this->assertNotNull($states->get('0'));
            for ($portion = 0; $portion < 160; $portion++) {
                $daemon->dispatch();
            }
            $this->assertCount(2, $daemon->mesh->snapshots);
            $this->assertCount(256, $daemon->mesh->snapshots[0]['rows']);
            $this->assertCount(255, $daemon->mesh->snapshots[1]['rows']);
            $this->assertSame(['id' => '0', 'name' => 'before'], $daemon->mesh->snapshots[0]['rows']['0']);
            $this->assertArrayNotHasKey('0', $daemon->mesh->snapshots[1]['rows']);
            $this->assertSame([], $daemon->mesh->snapshots[0]['scopeKeys']);
            $this->assertSame([], $daemon->mesh->snapshots[1]['scopeSetKeys']);
            $this->assertNull($states->get('0'));
            $this->assertSame($serializations, $states->get('255')->serializations, 'Both hand-overs read the cut, not the row');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($daemon);
            $loop->close();
        }
    }

    public function testADepartedReplicaRecipientReceivesNoPartOfAnUnfinishedOriginGroup(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        for ($id = 0; $id < 130; $id++) {
            $daemon->receive($daemon->rtSyncCreated('before', (string)$id));
        }
        $current = true;
        $route = static function () use (&$current): bool { return $current; };
        $delivery = new RtReplicaOfferBuild($daemon->mesh, $daemon->mesh->session('node-c'),
            $daemon->getAgentManagerDaemon()->rtNodeSourceMap()->sourceReports(),
            $daemon->getAgentManagerDaemon()->rtReplicaOriginMap(), [new RtSnapshotRead(DaemonManagerRtSyncPeerTestRtContext::ROWS)],
            new RtWorkScheduler(), $route)->delivery();
        $dispatch = new SignalDispatch(null, static fn() => $delivery);
        $dispatch->runPortion(64);
        $this->assertSame([], $daemon->mesh->replicaOffers);
        $current = false;
        $dispatch->runPortion(64);
        $this->assertFalse($dispatch->hasWork());
        $this->assertSame([], $daemon->mesh->replicaOffers);
    }

    public function testReplicaBuilderCapturesExactRowsOriginsAndClaimValuesBeforeItsFirstStep(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        foreach (['0', '07', '7', 'moved', 'recreated'] as $id) {
            $daemon->receiveFrom('3', $daemon->rtSyncCreated('before', $id));
        }
        $daemon->writeOwnRow('own', 'mine');
        $daemon->noteOwnAgent('owner', [DaemonManagerRtSyncPeerTestRtContext::ROWS], [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => ['own']]);
        $origins = $daemon->getAgentManagerDaemon()->rtReplicaOriginMap();
        $work = new RtWorkScheduler();
        $build = new RtReplicaOfferBuild($daemon->mesh, $daemon->mesh->session('node-c'),
            $daemon->getAgentManagerDaemon()->rtNodeSourceMap()->sourceReports(),
            $origins, [new RtSnapshotRead(DaemonManagerRtSyncPeerTestRtContext::ROWS)], $work);
        $daemon->noteOwnAgent('owner', []);
        $origins->note('node-d', DaemonManagerRtSyncPeerTestRtContext::ROWS, ['moved']);
        $origins->note('3', DaemonManagerRtSyncPeerTestRtContext::ROWS, ['moved']);
        $daemon->receive($daemon->rtSyncDeleted('recreated'));
        $daemon->receiveFrom('3', $daemon->rtSyncCreated('replacement', 'recreated'));
        $daemon->receiveFrom('3', $daemon->rtSyncCreated('late', 'late'));
        $serializations = $states->get('7')->serializations;
        $delivery = $build->delivery();
        $dispatch = new SignalDispatch(null, static fn() => $delivery);
        $dispatch->runPortion(2);
        $this->assertSame([], $daemon->mesh->replicaOffers);
        $this->assertSame($serializations, $states->get('7')->serializations);
        for ($pass = 0; $pass < 64 && $dispatch->hasWork(); $pass++) {
            $work->beginPass();
            $dispatch->runPortion(64);
        }
        $this->assertFalse($dispatch->hasWork());
        $this->assertSame([null, '3'], array_column($daemon->mesh->replicaOffers, 'originNodeId'));
        $this->assertSame(['own' => ['id' => 'own', 'name' => 'mine']], $daemon->mesh->replicaOffers[0]['rows']);
        $this->assertSame([
            '0' => ['id' => '0', 'name' => 'before'],
            '07' => ['id' => '07', 'name' => 'before'],
            '7' => ['id' => '7', 'name' => 'before'],
        ], $daemon->mesh->replicaOffers[1]['rows']);
        $this->assertSame($serializations, $states->get('7')->serializations, 'A cut row is read out without serializing it');
    }

    /**
     * A row this node can name no writer for travels in no frame: there is nothing to sign it
     * with, and a row with no source is one the receiver could never freeze.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     */
    public function testARowWithNoKnownWriterIsNotOffered(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->writeOwnRow(self::OWN_ROW_ID, 'Hedy');

        $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $this->assertSame([], $daemon->mesh->replicaOffers);
    }

    /**
     * A holder answers with the rows of its own set under its own name, as with the rows it owns
     * by name (HIL-1116): a row written here has no origin to name, so before this the owner of
     * a set did not answer with its rows at all. A copy of another set goes under its writer.
     *
     * @throws InvalidArgumentException When the signal name is empty
     * @throws InvalidFormatException When the local row is not one the state can be built from
     */
    public function testAHolderAnswersWithTheRowsOfItsOwnSetUnderItsOwnName(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->writeSetRow('a', '42', 'Ada');
        $daemon->receive($daemon->rtSyncCreatedInSet('b', '7', 'Grace'));
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );
        $collection = $daemon->mountSetCollection();
        $own = $collection->get('a');
        $replica = $collection->get('b');
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestSetState::class, $own);
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestSetState::class, $replica);
        $ownSerializations = $own->serializations;
        $replicaSerializations = $replica->serializations;

        $daemon->answerQuery('node-c', [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS]);

        $this->assertSame($ownSerializations, $own->serializations, 'Own-set classification reads the cut, not the row');
        $this->assertSame($replicaSerializations, $replica->serializations, 'Replica classification reads the cut, not the row');
        $this->assertSame(
            [
                [
                    'nodeId' => 'node-c',
                    'originNodeId' => null,
                    'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
                    'rows' => ['a' => ['id' => 'a', 'ownerId' => '42', 'name' => 'Ada']],
                ],
                [
                    'nodeId' => 'node-c',
                    'originNodeId' => self::REMOTE_NODE,
                    'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
                    'rows' => ['b' => ['id' => 'b', 'ownerId' => '7', 'name' => 'Grace']],
                ],
            ],
            $daemon->mesh->replicaOffers,
        );
    }

    /**
     * The rotation store is not answered about either, by the same predicate that keeps it out
     * of the hand-over and out of the request.
     */
    public function testTheRotationStoreIsNotAnsweredAbout(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $rotations = $daemon->mountRotationStore();
        $rotations->add(StateHilosSessionRotation::create(self::TICKET, 'session-token', [], 0.0));
        $daemon->noteOwnAgent('session_agent', [StateHilosSessionRotation::RT_COLLECTION]);

        $daemon->answerQuery('node-c', [StateHilosSessionRotation::RT_COLLECTION]);

        $this->assertSame([], $daemon->mesh->replicaOffers);
    }

    /**
     * The receiving half: the missing row is created and the one already held is left alone.
     * Topping up rather than replacing is what makes several answers to one request harmless,
     * and what keeps a row this node wrote between the question and the answer.
     *
     * @throws InvalidFormatException When the test row is not one the state can be built from
     * @throws HilosException When the write of the missing rows fails
     */
    public function testAnOfferCreatesWhatIsMissingAndLeavesWhatIsHeld(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->writeOwnRow(self::ROW_ID, 'Ada');

        $daemon->receiveOffer(self::REMOTE_NODE, [
            self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'stale'],
            self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Grace'],
        ]);

        $held = $collection->get(self::ROW_ID);
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestState::class, $held);
        $this->assertSame('Ada', $held->name, 'A row already here is not overwritten by a copy of it');
        $arrived = $collection->get(self::NEIGHBOUR_ROW_ID);
        $this->assertInstanceOf(DaemonManagerRtSyncPeerTestState::class, $arrived);
        $this->assertSame('Grace', $arrived->name);
    }

    /**
     * A row an agent of this node has claimed is passed over written or not: this node is its
     * source of truth, and a copy of how it looked elsewhere is not an improvement on none.
     *
     * @throws HilosException When the write of the missing rows fails
     */
    public function testAnOfferSkipsARowThisNodesOwnAgentClaimed(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->noteOwnAgent(
            'worker_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        $daemon->receiveOffer(self::REMOTE_NODE, [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'stale']]);

        $this->assertFalse($collection->has(self::ROW_ID), 'The row is this node\'s to write, empty or not');
        $this->assertSame([], $daemon->workerServer->frameTypes());
    }

    /**
     * An offer of a collection nothing on this node reads is passed over whole: a copy landing
     * after the last reader went would be kept current by nobody.
     *
     * @throws HilosException When the write of the missing rows fails
     */
    public function testAnOfferOfACollectionNobodyHereReadsIsPassedOver(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountSetCollection();

        $daemon->receiveOffer(self::REMOTE_NODE, ['b' => ['id' => 'b', 'ownerId' => '7', 'name' => 'Grace']],
            DaemonManagerRtSyncPeerTestRtContext::SET_ROWS);

        $this->assertFalse($collection->has('b'));
        $this->assertSame([], $daemon->workerServer->frameTypes());
    }

    /**
     * A linked node's request for one more snapshot is answered with the areas this node owns of
     * the collection it named, and of no other.
     */
    public function testASnapshotRequestIsAnsweredWithTheAreasOfTheAskedCollectionOnly(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mountSetCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));
        $daemon->noteOwnAgent('owner', [DaemonManagerRtSyncPeerTestRtContext::ROWS, DaemonManagerRtSyncPeerTestRtContext::SET_ROWS]);

        $daemon->answerRtSnapshotRequest($daemon->mesh->session(self::REMOTE_NODE), DaemonManagerRtSyncPeerTestRtContext::ROWS, 1);

        $this->assertSame([[
            'nodeId' => self::REMOTE_NODE,
            'collectionKey' => DaemonManagerRtSyncPeerTestRtContext::ROWS,
            'rows' => [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada']],
            'scopeKeys' => [],
            'scopeSetKeys' => [],
        ]], $daemon->mesh->snapshots);
    }

    /**
     * A published snapshot is answered applied, and the holds the link's stream keeps on the
     * collection's rows are lifted only after the workers were handed the rows (H4).
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAPublishedSnapshotLiftsTheLinksHoldsBehindTheWorkersRows(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('Ada'));

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, ['9' => ['id' => '9', 'name' => 'Grace']]);

        $this->assertSame([true], $daemon->snapshotAnswers);
        $this->assertSame([count($daemon->workerServer->frameTypes())], $daemon->recoveredAfterFrames);
        $this->assertSame([], $daemon->snapshotsAskedAgain);
    }

    /**
     * A live change of a row within the snapshot's area while it stages is a writer the cut did
     * not see: the generation is canceled and answered refused, and the node is asked for another.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testALiveChangeWithinTheAreaCancelsTheSnapshotAndAsksForAnother(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        // Rows enough for the generation to prepare in several portions, and a write of another
        // row of the area between every two of them: some land while the candidate is prepared.
        for ($id = 0; $id < 64; $id++) {
            $daemon->receive($daemon->rtSyncCreated('before', (string)$id));
        }
        $daemon->staging = static function (Generator $staging) use ($daemon): Generator {
            for ($write = 0; $staging->valid(); $write++) {
                $daemon->receive($daemon->rtSyncCreated('live', 'live-' . $write));
                $staging->send(yield $staging->current());
            }
        };

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, ['carried' => ['id' => 'carried', 'name' => 'Grace']]);

        $this->assertSame([false], $daemon->snapshotAnswers);
        $this->assertSame([true], $daemon->snapshotsAskedAgain);
        $this->assertSame([], $daemon->recoveredAfterFrames);
        $this->assertFalse($collection->has('carried'), 'A canceled generation publishes nothing');
    }

    /**
     * A snapshot reaching for what an agent here owns wholly is refused, and not asked for again:
     * the same cut would be refused again.
     */
    public function testASnapshotRefusedAsASecondOwnerIsNotAskedForAgain(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, ['9' => ['id' => '9', 'name' => 'Grace']]);

        $this->assertSame([false], $daemon->snapshotAnswers);
        $this->assertSame([], $daemon->snapshotsAskedAgain);
    }

    /**
     * A write of the snapshot's area here between two of its parts - a row another node writes, or
     * one a worker of this node removes - is a writer the cut did not see: the generation is
     * canceled from the snapshot's head on, not only once it is merged. The rest of the parts are
     * read out, the snapshot is answered refused and publishes nothing, a removed row is not brought
     * back, and the node is asked for another once, told a live change canceled this one.
     *
     * @param bool $removal Whether the write removes a row the cut carries rather than creating another
     * @throws InvalidArgumentException When the signal name is empty
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAWriteOfTheAreaBetweenPartsCancelsTheSnapshotAndAsksForAnotherOnce(bool $removal): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('before', 's1'));
        $daemon->staging = self::betweenParts(static function () use ($daemon, $collection, $removal): void {
            if ($removal) {
                // A worker of this node removes a row of the area, as its write reaches this copy.
                $collection->remove('s1');
            } else {
                $daemon->receiveFrom('node-c', $daemon->rtSyncCreated('foreign', 'f1'));
            }
        });

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::rowsInParts());

        $this->assertSame([false], $daemon->snapshotAnswers, 'The rest of the parts are read out, and the snapshot answered refused');
        $this->assertSame([true], $daemon->snapshotsAskedAgain, 'One request for another, told a live change canceled this one');
        $this->assertSame([], $daemon->recoveredAfterFrames);
        $this->assertFalse($collection->has('s0'), 'A canceled generation publishes nothing');
        $this->assertSame(!$removal, $collection->has('f1'));
        $this->assertSame(!$removal, $collection->has('s1'), 'A removed row is not brought back by the cut');
    }

    /**
     * A write outside the snapshot's area between two of its parts cancels nothing, and the
     * generation does not take it as its history before its candidate is begun: the copy holds the
     * row once, as written, beside the area the snapshot replaced.
     *
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function testAWriteOutsideTheAreaBetweenPartsStandsBesideThePublishedSnapshot(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $rows = self::rowsInParts();
        $daemon->staging = self::betweenParts(static function () use ($daemon): void {
            $daemon->receiveFrom('node-c', $daemon->rtSyncCreated('outside', 'o1'));
        });

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, $rows, array_keys($rows));

        $this->assertSame([true], $daemon->snapshotAnswers);
        $this->assertSame([], $daemon->snapshotsAskedAgain);
        foreach ($rows as $stateId => $row) {
            $this->assertSame($row, RtSnapshot::row(DaemonManagerRtSyncPeerTestRtContext::ROWS, $stateId));
        }
        $this->assertSame(['id' => 'o1', 'name' => 'outside'], RtSnapshot::row(DaemonManagerRtSyncPeerTestRtContext::ROWS, 'o1'));
        $this->assertCount(count($rows) + 1, $collection->toArray(), 'Each row stands once');
    }

    /**
     * The rows and sets an agent of this node claims are left out of a linked node's snapshot: a
     * write of them between its parts is this node's own and cancels nothing, and at publication
     * such a row is neither replaced by the cut nor swept for missing from it - even one the copy
     * still knows as the sender's.
     *
     * @throws InvalidArgumentException When the signal name is empty
     * @throws InvalidFormatException When a test row cannot be built
     */
    public function testRowsAndSetsThisNodeClaimsAreWrittenBetweenPartsAndLeftOutOfTheSnapshot(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('the sender\'s copy', self::NEIGHBOUR_ROW_ID));
        $daemon->writeOwnRow(self::OWN_ROW_ID, 'ours');
        $daemon->noteOwnAgent(
            'row_agent',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::NEIGHBOUR_ROW_ID, self::OWN_ROW_ID]],
        );
        $daemon->staging = self::betweenParts(static function () use ($collection): void {
            foreach ([self::NEIGHBOUR_ROW_ID, self::OWN_ROW_ID] as $stateId) {
                $collection[$stateId]->name = 'written here between parts';
                $collection[$stateId]->markRtSyncBaseline();
            }
        });

        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            [...self::rowsInParts(), self::OWN_ROW_ID => ['id' => self::OWN_ROW_ID, 'name' => 'the sender\'s']],
        );

        $this->assertSame([true], $daemon->snapshotAnswers);
        $this->assertSame([], $daemon->snapshotsAskedAgain);
        foreach ([self::NEIGHBOUR_ROW_ID, self::OWN_ROW_ID] as $stateId) {
            $this->assertSame(['id' => $stateId, 'name' => 'written here between parts'],
                RtSnapshot::row(DaemonManagerRtSyncPeerTestRtContext::ROWS, $stateId), 'A claimed row is neither replaced nor swept');
        }
        $this->assertTrue($collection->has('s0'));

        $sets = $daemon->mountSetCollection();
        $daemon->writeSetRow('own', '42', 'ours');
        $daemon->originMap()->note(self::REMOTE_NODE, DaemonManagerRtSyncPeerTestRtContext::SET_ROWS, ['own']);
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );
        $daemon->staging = self::betweenParts(static function () use ($daemon): void {
            $daemon->writeSetRow('own-too', '42', 'ours, written between parts');
        });

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::SET_ROWS, self::rowsInParts('7'));

        $this->assertSame([true, true], $daemon->snapshotAnswers);
        $this->assertSame([], $daemon->snapshotsAskedAgain);
        foreach (['own', 'own-too', 's0'] as $stateId) {
            $this->assertTrue($sets->has($stateId), "{$stateId} stands after the publication");
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSnapshotInputKeepsOneLocalClaimBasis(bool $temporaryClaimOfItsRow): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collectionKey = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $other = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $row = self::NEIGHBOUR_ROW_ID;
        $daemon->mountCollection();
        $daemon->receive($daemon->rtSyncCreated('before the cut', $row));
        if (!$temporaryClaimOfItsRow) {
            $daemon->noteOwnAgent('unrelated', [$collectionKey], [$collectionKey], [$collectionKey => [self::OWN_ROW_ID]]);
        }
        $daemon->staging = static function (Generator $staging) use ($daemon, $collectionKey, $other, $row, $temporaryClaimOfItsRow): Generator {
            $portion = 0;
            while ($staging->valid()) {
                $work = $staging->current();
                if ($work instanceof RtWork && $work->bytes > 0) {
                    ++$portion;
                    if ($temporaryClaimOfItsRow && $portion === 1) {
                        $daemon->noteOwnAgent('temporary', [$collectionKey], [$collectionKey], [$collectionKey => [$row]]);
                    } elseif ($temporaryClaimOfItsRow && $portion === 2) {
                        $daemon->noteOwnAgent('temporary', []);
                    } elseif (!$temporaryClaimOfItsRow) {
                        $daemon->noteOwnAgent(
                            'unrelated', [$collectionKey, $other], [$collectionKey, $other],
                            [$collectionKey => [self::OWN_ROW_ID], $other => [(string)$portion]],
                        );
                    }
                }
                $staging->send(yield $work);
            }
        };
        $daemon->receiveSnapshot($collectionKey, [$row => ['id' => $row, 'name' => 'from the cut']]);

        self::assertSame([!$temporaryClaimOfItsRow], $daemon->snapshotAnswers);
        self::assertSame($temporaryClaimOfItsRow ? [false] : [], $daemon->snapshotsAskedAgain);
        self::assertSame($temporaryClaimOfItsRow ? 'before the cut' : 'from the cut', RtSnapshot::row($collectionKey, $row)['name']);
    }

    /**
     * Another node's snapshot of its own area of the collection, published while this one still
     * arrives in parts, leaves this one staging: nothing of it was built on what that publication
     * replaced. Both areas stand, and nobody is asked again.
     */
    public function testAnotherNodesSnapshotPublishedBetweenPartsLeavesThisOneStaging(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $rows = self::rowsInParts();
        $daemon->staging = self::betweenParts(static function () use ($daemon): void {
            $daemon->staging = null;
            $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, ['c1' => ['id' => 'c1', 'name' => 'theirs']], ['c1'],
                [], 'node-c');
        });

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, $rows, array_keys($rows));

        $this->assertSame([true, true], $daemon->snapshotAnswers, 'The other snapshot is published between the parts, this one after them');
        $this->assertSame([], $daemon->snapshotsAskedAgain);
        foreach (['c1', ...array_keys($rows)] as $stateId) {
            $this->assertTrue($collection->has($stateId), "{$stateId} stands after both publications");
        }
    }

    /**
     * A holder's offer of the collection made, between two parts of a snapshot, by the very node
     * whose snapshot of it stages here carries the rows of the cut: it is passed over, and the
     * snapshot is published. The same offer from another node is written, and as a writer of the
     * area cancels the snapshot.
     *
     * @param string $offeredBy Node the offer is made by
     * @param bool $published Whether the snapshot is published
     * @throws HilosException When the write of the missing rows fails
     */
    #[TestWith([self::REMOTE_NODE, true])]
    #[TestWith(['node-c', false])]
    public function testAnOfferBetweenPartsByTheNodeWhoseSnapshotStagesIsPassedOver(string $offeredBy, bool $published): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $rows = self::rowsInParts();
        $daemon->staging = self::betweenParts(static function () use ($daemon, $rows, $offeredBy): void {
            $daemon->receiveOffer($offeredBy, ['s3' => $rows['s3']]);
        });

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, $rows);

        $this->assertSame([$published], $daemon->snapshotAnswers);
        $this->assertSame($published ? [] : [true], $daemon->snapshotsAskedAgain);
        $this->assertSame($published, $collection->has('s0'));
        $this->assertTrue($collection->has('s3'));
    }

    /**
     * A request for one more snapshot of a collection this node owns nothing of is answered with
     * nothing, though it holds a copy: the asking link's request waits until the next snapshot of
     * the collection reaches it, a hand-over, or the link is replaced.
     *
     * @throws InvalidFormatException When the test row cannot be built
     */
    public function testASnapshotRequestForACollectionThisNodeOwnsNothingOfCutsNone(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $collection->add(DaemonManagerRtSyncPeerTestState::fromRow(['id' => self::ROW_ID, 'name' => 'Ada']));

        $daemon->answerRtSnapshotRequest($daemon->mesh->session(self::REMOTE_NODE), DaemonManagerRtSyncPeerTestRtContext::ROWS, 1);

        $this->assertSame([], $daemon->mesh->snapshots);
    }

    /**
     * A row of a set claimed here is passed over in an offer, as a row claimed by name is: this
     * node is where the rows of its set come from. A row of another set is taken as usual.
     *
     * @throws HilosException When the write of the missing rows fails
     */
    public function testAnOfferSkipsARowOfThisNodesOwnSet(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountSetCollection();
        $daemon->workerReads(DaemonManagerRtSyncPeerTestRtContext::SET_ROWS);
        $daemon->noteOwnAgent(
            'set_agent',
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS],
            [],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => []],
            [DaemonManagerRtSyncPeerTestRtContext::SET_ROWS => '42'],
        );

        $daemon->receiveOffer(
            self::REMOTE_NODE,
            [
                'a' => ['id' => 'a', 'ownerId' => '42', 'name' => 'stale'],
                'b' => ['id' => 'b', 'ownerId' => '7', 'name' => 'Grace'],
            ],
            DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
        );

        $this->assertFalse($collection->has('a'), 'The rows of its set are this node\'s to write');
        $this->assertTrue($collection->has('b'));
    }

    /**
     * Creations and not one deletion, because nothing was deleted: an offer speaks for no scope,
     * so there is no row it can say has stopped existing.
     *
     * @throws HilosException When the write of the missing rows fails
     */
    public function testTheWorkersHearOnlyCreatesFromAnOffer(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->receiveOffer(self::REMOTE_NODE, [
            self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada'],
            self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Grace'],
        ]);

        $this->assertSame(
            [SignalTypeConstants::RT_SYNC_CREATED, SignalTypeConstants::RT_SYNC_CREATED],
            $daemon->workerServer->frameTypes(),
        );
    }

    /**
     * What arrived is a replica of the origin's rows and it is current as of now, so the origin
     * map is told - without it a lost link could freeze neither those rows nor anything else.
     *
     * @throws HilosException When the write of the missing rows fails
     */
    public function testTheRowsAnOfferBringsAreRememberedAsTheOriginsOwn(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();

        $daemon->receiveOffer(self::REMOTE_NODE, [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada']]);

        $this->assertSame(
            self::REMOTE_NODE,
            $daemon->originMap()->nodeOfRow(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
        );
    }

    /**
     * The claim itself is what the leader is told, and it is told per agent (HIL-696): the
     * verdict it may reach stops ONE agent, so a node-level answer would name nobody to stop.
     * Both axes travel with it, and the identity a placement frame is addressed with comes off
     * the agent id, which is the only identity a worker report carries.
     */
    public function testWhatThisNodeReportsIsEachAgentsOwnClaim(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent(
            'rooms_agent:4',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS, StateHilosSessionRotation::RT_COLLECTION],
            [StateHilosSessionRotation::RT_COLLECTION],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
        );

        $claims = $daemon->ownClaims();

        $this->assertCount(1, $claims);
        $this->assertSame('rooms_agent:4', $claims[0]->agentId);
        $this->assertSame('rooms_agent', $claims[0]->agentType);
        $this->assertSame('4', $claims[0]->agentIndex);
        $this->assertSame(
            [StateHilosSessionRotation::RT_COLLECTION],
            $claims[0]->partialCollectionKeys,
            'A claim short of an operation says so, or a legitimate co-owner would read as a split',
        );
        $this->assertSame(
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]],
            $claims[0]->keysByCollection,
        );
    }

    /**
     * An agent that stopped claims nothing, and the report says so rather than falling silent:
     * silence would leave the leader holding a right nobody has, and the next node to claim it
     * would be refused in favour of an agent that is gone.
     */
    public function testANodeWhoseAgentsStoppedReportsAnEmptyClaim(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        $daemon->noteOwnAgent('rooms_agent', []);

        $this->assertSame([], $daemon->ownClaims());
    }

    /**
     * The whole point of the guard, seen from the counter an acceptance run reads: the split is
     * named from the DECLARATIONS, before either owner has written anything, so the counter that
     * moves is the claim one and the replica counters stay where they were.
     */
    public function testTheLeaderNamesTheSplitBeforeAnyReplicaHasBeenSent(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;

        $daemon->applyRemoteRtClaims('node-b', [new PeerRtClaimEntry('library', 'library', null, [$collection])]);
        $daemon->applyRemoteRtClaims('node-c', [new PeerRtClaimEntry('twin', 'twin', null, [$collection])]);

        $inspect = $daemon->inspectRtReplicas();
        $this->assertSame(1, $inspect[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS]);
        $this->assertSame(
            0,
            $inspect[ClusterCommandConstants::FIELD_RT_REFUSED],
            'Nothing was written, so the replica path had nothing to refuse',
        );
    }

    /**
     * A fresh leader starts the term with its own ownership in the claim map, so a
     * peer's first conflicting report loses even before any replica is written.
     */
    public function testAFreshLeaderHoldsItsOwnClaimAheadOfEveryReply(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $daemon->noteOwnAgent('rooms_agent', [$collection]);
        $daemon->onBecameLeader(1);

        ob_start();
        try {
            $daemon->applyRemoteRtClaims('node-b', [new PeerRtClaimEntry('twin', 'twin', null, [$collection])]);
        } finally {
            $logged = (string) ob_get_clean();
        }

        $this->assertSame(1, $daemon->inspectRtReplicas()[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS]);
        $this->assertStringContainsString('claimed on two nodes', $logged);
        $this->assertStringContainsString('and node-b agent twin', $logged);
    }

    /**
     * A peer reply admitted during the leader's report assembly waits for that same effect
     * to fold the local claims.
     */
    public function testAReplyAdmittedWhileTheLeaderStillBuildsItsReportLosesToIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        // Give the local report more row keys than the first dispatch portion can visit.
        $daemon->noteOwnAgent('rooms_agent', [$collection], [], [$collection => array_map(strval(...), range(1, 256))]);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);

        ob_start();
        try {
            $daemon->onBecameLeader(1);
            $this->assertCount(1, SignalDispatcherFixture::owner($daemon)->retainedState()?->effects ?? []);
            $daemon->applyRemoteRtClaims(self::REMOTE_NODE, [
                new PeerRtClaimEntry('twin', 'twin', null, [$collection], [], [$collection => [self::ROW_ID]]),
            ]);
            $this->assertSame(0, $daemon->inspectRtReplicas()[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS]);

            for ($portion = 0; $portion < 32; $portion++) {
                $daemon->dispatch();
            }
        } finally {
            $logged = (string) ob_get_clean();
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($daemon);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }

        $this->assertSame(1, $daemon->inspectRtReplicas()[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS]);
        $this->assertStringContainsString('and node-b agent twin', $logged);
    }

    /**
     * An unfinished election report expires with its own term, even when this node leads again.
     *
     * @param bool $reelected Whether a new local election precedes the old effect's completion
     */
    #[TestWith([false], 'follower')]
    #[TestWith([true], 'reelected')]
    public function testAnElectionReportFromALostTermLeavesTheClaimMapAndFrozenCopyAlone(bool $reelected): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();
        $daemon->askForMissing();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->mesh->linked = [];
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $daemon->workerLinkClosed(DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX);
        $daemon->announceInterest();

        $collectionKey = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $daemon->noteOwnAgent('fleet:7', [$collectionKey], [], [$collectionKey => array_map(strval(...), range(1, 256))]);
        $leader = true;
        $term = 1;
        $leadership = $this->createMockForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
        $leadership->method('amLeader')->willReturnCallback(static function () use (&$leader): bool {
            return $leader;
        });
        $leadership->method('term')->willReturnCallback(static function () use (&$term): int {
            return $term;
        });
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerLeadership($leadership);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $this->assertSame(self::FROZE_AT, RtStaleness::staleSince($collectionKey, self::ROW_ID));
            $daemon->onBecameLeader($term);
            $this->assertCount(1, SignalDispatcherFixture::owner($daemon)->retainedState()?->effects ?? []);

            $daemon->noteOwnAgent('fleet:7', []);
            $daemon->onLostLeadership($term);
            $leader = false;
            $term++;

            $registry = new ReflectionProperty(DaemonManager::class, 'rtClaimRegistry')->getValue($daemon);
            $holdings = null;
            SignalDispatcherFixture::queue($daemon, static function () use ($registry, &$holdings): Generator {
                $holdings = new ReflectionProperty($registry, 'byNode')->getValue($registry);
                yield;
            });
            if ($reelected) {
                $leader = true;
                $daemon->onBecameLeader($term);
            }

            for ($portion = 0; $portion < 32; $portion++) {
                $daemon->dispatch();
            }

            $this->assertSame([], $holdings, 'The old report finishes ahead of any report for the new term');
            $this->assertTrue($collection->has(self::ROW_ID), 'The old local report cannot drop the frozen remote row');
            $this->assertSame(self::FROZE_AT, RtStaleness::staleSince($collectionKey, self::ROW_ID));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'discardSignalDispatch')->invoke($daemon);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
            Hilos::$cluster = $previousCluster;
        }
    }

    /**
     * The window failover opens, and what it cost before this was closed (HIL-913): the node goes,
     * `onNodeLeft` forgets the rights its agents held, and a frame that left before it did arrives
     * after. Folded, it hands the departed node its claims back — and the survivor the leader has
     * just moved that agent onto is then refused in favour of a node that is not there.
     */
    public function testAReportFromANodeThatLeftDoesNotRaiseWhatWasForgotten(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $daemon->departedNodes[] = 'node-b';

        $daemon->applyRemoteRtClaims('node-b', [new PeerRtClaimEntry('library', 'library', null, [$collection])]);
        $daemon->applyRemoteRtClaims('node-c', [new PeerRtClaimEntry('twin', 'twin', null, [$collection])]);

        $this->assertSame(
            0,
            $daemon->inspectRtReplicas()[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS],
            'A node that has left holds nothing, so the survivor had nobody to lose the right to',
        );
    }

    /**
     * And the threshold is membership, not silence: a node the registry cannot name yet is a
     * report that outran gossip, and dropping it would lose a claim nobody would restate until
     * ownership next moved. Only a node KNOWN to be down is ignored, so everything else is
     * judged exactly as it was.
     */
    public function testAReportFromANodeTheRegistryDoesNotKnowIsStillJudged(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;

        $daemon->applyRemoteRtClaims('node-b', [new PeerRtClaimEntry('library', 'library', null, [$collection])]);
        $daemon->applyRemoteRtClaims('node-c', [new PeerRtClaimEntry('twin', 'twin', null, [$collection])]);

        $this->assertSame(
            1,
            $daemon->inspectRtReplicas()[ClusterCommandConstants::FIELD_RT_CLAIM_CONFLICTS],
            'Nothing said the node was gone, so the split is named the way it always was',
        );
    }

    /**
     * And the node the verdict is against counts it at its own end, which is what an operator
     * reading one node has to go on.
     */
    public function testTheRefusedNodeCountsTheVerdictAgainstIt(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();

        $daemon->applyRtClaimRefusal(new RtClaimRefusal(
            collectionKey: DaemonManagerRtSyncPeerTestRtContext::ROWS,
            stateIds: [],
            agentType: 'twin',
            agentIndex: null,
            agentId: 'twin',
            holderNodeId: 'node-b',
            holderAgentId: 'library',
            authorityTerm: 0,
        ));

        $this->assertSame(1, $daemon->inspectRtReplicas()[ClusterCommandConstants::FIELD_RT_CLAIM_REFUSALS]);
    }

    /**
     * A claim is ANNOUNCED to everybody, not addressed at the leader, and that is the difference
     * between a guard that works and one that is silent exactly where it is needed (HIL-696).
     * Consensus runs on the master set alone, so a data-plane node keeps an inert leadership seam
     * and can never name the leader — and data-plane nodes are where placed agents live. An
     * addressed report was dropped on every one of them, which the cluster stand caught: a second
     * owner ran for a full minute with nothing said.
     */
    public function testAClaimGoesToTheWholeMeshBecauseANodeCannotAlwaysNameTheLeader(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->noteOwnAgent('rooms_agent', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);

        $daemon->publishClaims();

        $this->assertCount(1, $daemon->mesh->announcedClaims);
        $this->assertSame('rooms_agent', $daemon->mesh->announcedClaims[0][0]->agentId);
    }

    /**
     * @param string $door Accepted RT source door
     * @param bool $existing Whether the row was known before the last link closed
     */
    #[TestWith(['delta', true])]
    #[TestWith(['delta', false])]
    #[TestWith(['snapshot', true])]
    #[TestWith(['snapshot', false])]
    #[TestWith(['offer', false])]
    public function testAcceptedRtWorkCannotThawAfterItsOriginWasLost(string $door, bool $existing): void
    {
        $previousCluster = Hilos::$cluster;
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        if ($existing) {
            $daemon->receive($daemon->rtSyncCreated('before'));
        }
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($daemon);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $head = 0;
            SignalDispatcherFixture::queue($daemon,
                static function () use (&$head): Generator {
                    yield;
                    for ($step = 0; $step < 512; $step++) {
                        $head++;
                        yield;
                    }
                });
            $this->acceptRtFrame($daemon, $door, 'accepted', $existing);
            self::assertLessThan(512, $head);
            $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
            $daemon->noteNodeReachable(self::REMOTE_NODE);
            $daemon->workerServer->forgetFrames();
            for ($portion = 0; $portion < 32; $portion++) {
                $daemon->dispatch();
            }
            self::assertSame('accepted', $states->get(self::ROW_ID)?->name, 'Keep the last accepted data');
            self::assertSame(self::REMOTE_NODE, $daemon->originMap()->nodeOfRow(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
            self::assertSame(self::FROZE_AT, RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
            foreach ($daemon->workerServer->getClients() as $worker) {
                self::assertInstanceOf(DaemonManagerRtSyncPeerTestWorkerClient::class, $worker);
                self::assertNotEmpty($worker->stalenessFrames(), 'A late-added replica must also freeze in the worker');
                foreach ($worker->stalenessFrames() as $frame) {
                    self::assertNotNull($frame[WorkerRtStalenessMessageDTO::FIELD_SINCE], 'Old accepted data must issue no worker thaw');
                }
            }
            $this->acceptRtFrame($daemon, 'delta', 'confirmed later', true);
            for ($portion = 0; $portion < 8; $portion++) {
                $daemon->dispatch();
            }
            self::assertSame('confirmed later', $states->get(self::ROW_ID)?->name);
            self::assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
            self::assertContains(WorkerConstants::MESSAGE_RT_STALENESS, $daemon->workerServer->frameTypes());
            foreach ($daemon->workerServer->getClients() as $worker) {
                $freshness = $worker->stalenessFrames();
                self::assertNull($freshness[array_key_last($freshness)][WorkerRtStalenessMessageDTO::FIELD_SINCE]);
            }
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
            Hilos::$cluster = $previousCluster;
        }
    }

    public function testTheLossAfterHandoverPublicationFollowsItsWorkerWriteAndThaw(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $daemon->receive($daemon->rtSyncCreated('before the handover'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $worker = $daemon->workerServer->worker();
        $worker->forgetFrames();
        $lossAt = self::FROZE_AT + 1.0;
        $session = $daemon->mesh->session(self::REMOTE_NODE);
        $endedAtPublication = false;
        $daemon->staging = function (Generator $staging) use ($daemon, $worker, $states, $session, $lossAt, &$endedAtPublication): Generator {
            while ($staging->valid()) {
                if (!$endedAtPublication && $states->get(self::ROW_ID)?->name === 'confirmed by the handover') {
                    self::assertSame([], $worker->frameTypes(), 'The published row and its thaw are still owed to this worker');
                    $daemon->noteNodeUnreachable(self::REMOTE_NODE, $lossAt, $session);
                    self::assertFalse($session->rtReplicasFrozen);
                    self::assertSame([], $worker->frameTypes(), 'The second loss follows the promised row and thaw');
                    $endedAtPublication = true;
                }
                $staging->send(yield $staging->current());
            }
        };
        $daemon->receiveSnapshot($collection, [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'confirmed by the handover']]);
        $daemon->dispatch();
        self::assertTrue($endedAtPublication);
        self::assertTrue($session->rtReplicasFrozen);
        self::assertSame([true], $daemon->snapshotAnswers);
        self::assertSame([
            SignalTypeConstants::RT_SYNC_DELETED,
            SignalTypeConstants::RT_SYNC_CREATED,
            WorkerConstants::MESSAGE_RT_STALENESS,
            WorkerConstants::MESSAGE_RT_STALENESS,
        ], $worker->frameTypes());
        self::assertSame([null, $lossAt], array_column($worker->stalenessFrames(), WorkerRtStalenessMessageDTO::FIELD_SINCE));
        self::assertSame($lossAt, RtStaleness::staleSince($collection, self::ROW_ID));
    }

    public function testALargePublishedHandoverRegistersLossPromisesInPortionsBeforeWorkerWrites(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $worker = $daemon->workerServer->worker();
        $worker->onOperation = static function (RtSyncStreamOperation $operation) use ($worker): void {
            $stream = $worker->rtSyncStream();
            $stream->receive(RtSyncStreamFrame::ack($stream->streamId, $operation->revision, 0, RtSyncStreamStatus::Applied));
        };
        $rows = [];
        for ($offset = 0; $offset < RtWorkBudget::DEFAULT_STEPS + 16; ++$offset) {
            $id = 'published-' . $offset;
            $daemon->receive($daemon->rtSyncCreated('before publication', $id));
            $rows[$id] = ['id' => $id, 'name' => 'confirmed by the handover'];
        }
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $worker->forgetFrames();
        $lossAt = self::FROZE_AT + 1.0;
        $session = $daemon->mesh->session(self::REMOTE_NODE);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $observed = false;
            $head = array_key_first($rows);
            $count = count($rows);
            $daemon->staging = function (Generator $stage) use (
                $daemon, $worker, $collection, $states, $session, $lossAt, $count, $head, &$observed,
            ): Generator {
                while ($stage->valid()) {
                    if (!$observed && $states->get($head)?->name === 'confirmed by the handover') {
                        $daemon->noteNodeUnreachable(self::REMOTE_NODE, $lossAt, $session);
                        $departures = new ReflectionProperty(DaemonManager::class, 'rtReplicaDepartures')->getValue($daemon);
                        $departure = $departures[$session];
                        self::assertGreaterThan(0, $departure->pendingHandoverThaws);
                        self::assertLessThan($count, $departure->pendingHandoverThaws);
                        self::assertFalse($session->rtReplicasFrozen);
                        self::assertSame([], $worker->frameTypes());

                        $independent = new RtSyncStreamChannel(
                            static function (RtSyncStreamFrame $frame) use ($departure, $count, &$observed): void {
                                self::assertLessThan($count, $departure->pendingHandoverThaws);
                                self::assertSame(1, $frame->sequence);
                                $observed = true;
                            },
                            static fn (): null => null,
                            static function (): void {},
                        );
                        $independent->send(new RtSyncCreatedSignalData($collection, 'independent-row', ['name' => 'another link']));
                        $daemon->wakeRtSyncStream($independent);
                        $daemon->dispatch();
                        self::assertTrue($observed);
                        self::assertSame([], $worker->frameTypes());
                    }
                    $stage->send(yield $stage->current());
                }
            };
            $daemon->receiveSnapshot($collection, $rows);
            for ($step = 0; $step < $count * 8 && !$session->rtReplicasFrozen; ++$step) {
                $daemon->dispatch();
            }
            self::assertTrue($observed);
            self::assertTrue($session->rtReplicasFrozen, 'The last original worker visit must release the departed session');
            self::assertSame([true], $daemon->snapshotAnswers);
            $freshness = $worker->stalenessFrames();
            self::assertCount(2 * count($rows), $freshness);
            $tail = array_slice($freshness, -2);
            self::assertSame([null, $lossAt], array_column($tail, WorkerRtStalenessMessageDTO::FIELD_SINCE));
            self::assertSame($lossAt, RtStaleness::staleSince($collection, array_key_last($rows)));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    public function testPublishedHandoverReservesOriginalTurnsBeforePlacingWorkerVisitsInPortions(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        $server = $daemon->workerServer;
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $leaving = $server->worker();
        $survivors = [$server->addWorker($leaving->getWorkerIndex() + 1), $server->addWorker($leaving->getWorkerIndex() + 2)];
        $server->setRtSyncStreamWake($daemon->wakeRtSyncStream(...));
        foreach ([$leaving, ...$survivors] as $worker) {
            $daemon->getAgentManagerDaemon()->handleSourceInterest(new WorkerSourceInterestDTO([$collection], [], 1), $worker->getWorkerIndex());
            $worker->onOperation = static function (RtSyncStreamOperation $operation) use ($worker): void {
                $stream = $worker->rtSyncStream();
                $stream->receive(RtSyncStreamFrame::ack($stream->streamId, $operation->revision, 0, RtSyncStreamStatus::Applied));
            };
        }
        $daemon->receive($daemon->rtSyncCreated('before publication'));
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $server->forgetFrames();
        $first = $daemon->mesh->session(self::REMOTE_NODE);
        $second = new PeerNodeSession($daemon->peerServer, self::REMOTE_NODE, '0000000000000002', 'test-start', static fn () => null);
        $lossAt = self::FROZE_AT + 1.0;
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            $replacement = null;
            $daemon->staging = function (Generator $stage) use (
                $daemon, $states, $server, $collection, $leaving, $survivors, $first, $second, $lossAt, &$replacement,
            ): Generator {
                $departures = null;
                while ($stage->valid()) {
                    if ($departures === null && $states->get(self::ROW_ID)?->name === 'published') {
                        $daemon->noteNodeUnreachable(self::REMOTE_NODE, $lossAt, $first);
                        $daemon->noteNodeUnreachable(self::REMOTE_NODE, $lossAt + 1.0, $second);
                        $departures = new ReflectionProperty(DaemonManager::class, 'rtReplicaDepartures')->getValue($daemon);
                    }
                    if ($replacement === null && $departures !== null && !$departures[$first]->visits->isEmpty()) {
                        self::assertSame(1, $departures[$first]->visits->count());
                        self::assertTrue($departures[$second]->visits->isEmpty(), 'The current step places only the first original visit');
                        self::assertSame(1, $departures[$first]->pendingHandoverThaws);
                        self::assertSame(1, $departures[$second]->pendingHandoverThaws);
                        self::assertFalse($first->rtReplicasFrozen);
                        self::assertFalse($second->rtReplicasFrozen);
                        $leaving->rtSyncStream()->close();
                        $server->removeClient($leaving);
                        $replacement = $server->addWorker($leaving->getWorkerIndex());

                        $cut = 1;
                        $later = new RtSyncCreatedSignalData($collection, self::ROW_ID, ['id' => self::ROW_ID, 'name' => 'confirmed later']);
                        $thaw = new WorkerRtStalenessMessageDTO($collection, [self::ROW_ID], null);
                        foreach ($survivors as $worker) {
                            $stream = $worker->rtSyncStream();
                            $stream->sendSnapshot($collection, RtSnapshotScope::whole(), staleRows: [self::ROW_ID => $lossAt], announcement: $cut);
                            $stream->send($later);
                            $worker->sendRtStaleness($thaw, $thaw->toJson());
                            self::assertFalse($stream->pump(new RtWorkBudget()), 'Only completion of preparation can open the reserved turn');
                            self::assertSame([], $worker->snapshotAnnouncements());
                            self::assertSame([null], array_column($worker->stalenessFrames(), WorkerRtStalenessMessageDTO::FIELD_SINCE));
                        }
                        $replacement->rtSyncStream()->send($later);
                        self::assertSame([SignalTypeConstants::RT_SYNC_CREATED], $replacement->frameTypes(), 'New slot has its own ready turn');
                    }
                    $stage->send(yield $stage->current());
                }
            };
            $daemon->receiveSnapshot($collection, [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'published']]);
            for ($step = 0; $step < 32 && (!$first->rtReplicasFrozen || !$second->rtReplicasFrozen); ++$step) {
                $daemon->dispatch();
            }
            self::assertInstanceOf(
                DaemonManagerRtSyncPeerTestWorkerClient::class, $replacement, 'The source yields with a prefix of worker visits placed',
            );
            self::assertTrue($first->rtReplicasFrozen);
            self::assertTrue($second->rtReplicasFrozen);
            self::assertSame([true], $daemon->snapshotAnswers);
            self::assertSame([SignalTypeConstants::RT_SYNC_CREATED], $replacement->frameTypes());
            self::assertNotContains($lossAt, array_column($leaving->stalenessFrames(), WorkerRtStalenessMessageDTO::FIELD_SINCE));
            foreach ($survivors as $worker) {
                self::assertSame([
                    SignalTypeConstants::RT_SYNC_DELETED,
                    SignalTypeConstants::RT_SYNC_CREATED,
                    WorkerConstants::MESSAGE_RT_STALENESS,
                    WorkerConstants::MESSAGE_RT_STALENESS,
                    WorkerConstants::MESSAGE_RT_STALENESS,
                    SignalTypeConstants::RT_SYNC_CREATED,
                    WorkerConstants::MESSAGE_RT_STALENESS,
                ], $worker->frameTypes());
                self::assertSame([null, $lossAt, $lossAt, null], array_column($worker->stalenessFrames(), WorkerRtStalenessMessageDTO::FIELD_SINCE));
                self::assertSame([1], $worker->snapshotAnnouncements());
                self::assertSame([[self::ROW_ID => $lossAt]], $worker->snapshotStaleness);
            }
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
        }
    }

    /** @param string $replacement Runtime/source replacement or a new receipt after reconnection */
    #[TestWith(['runtime'])]
    #[TestWith(['origins'])]
    #[TestWith(['sources'])]
    #[TestWith(['reconnect'])]
    public function testRtReceiptLossNeverTransfersToAnotherSourceLifetime(string $replacement): void
    {
        $previousCluster = Hilos::$cluster;
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($daemon);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            SignalDispatcherFixture::queue($daemon, static function (): Generator {
                yield;
                for ($step = 0; $step < 512; $step++) {
                    yield;
                }
            });
            $this->acceptRtFrame($daemon, 'delta', 'old source', false);
            $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
            if ($replacement === 'runtime') {
                Hilos::$rt = new DaemonManagerRtSyncPeerTestRtContext();
                Hilos::$rt->configure();
            } elseif ($replacement === 'origins') {
                new ReflectionProperty(AgentManagerDaemon::class, 'rtReplicaOriginMap')->setValue(
                    $daemon->getAgentManagerDaemon(), new RtReplicaOriginMap(),
                );
            } elseif ($replacement === 'sources') {
                new ReflectionProperty(AgentManagerDaemon::class, 'rtNodeSourceMap')->setValue(
                    $daemon->getAgentManagerDaemon(), new RtNodeSourceMap(),
                );
            }
            $daemon->noteNodeReachable(self::REMOTE_NODE);
            for ($portion = 0; $portion < 32; $portion++) {
                $daemon->dispatch();
            }
            if ($replacement !== 'reconnect') {
                self::assertNull(Hilos::$rt->rows->get(self::ROW_ID), 'An old receipt cannot write through a replaced source');
                self::assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
                self::assertNull($states->get(self::ROW_ID));
            } else {
                self::assertSame('old source', $states->get(self::ROW_ID)?->name);
                self::assertSame(self::FROZE_AT, RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
            }
            $this->acceptRtFrame($daemon, 'snapshot', 'new confirmation', false);
            for ($portion = 0; $portion < 8; $portion++) {
                $daemon->dispatch();
            }
            self::assertSame('new confirmation', Hilos::$rt->rows->get(self::ROW_ID)?->name);
            self::assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
            Hilos::$cluster = $previousCluster;
        }
    }

    /**
     * A streamed operation is confirmed as of the arrival of its final part, not of its apply: a
     * loss of the origin noted while the master's pump of the link still waits in the effect queue
     * freezes the row the operation first creates - and the operation is still applied, frozen,
     * when the node's session itself is gone by then.
     *
     * @param bool $sessionGone Whether nothing holds the session any more when the pump applies
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAStreamedOperationIsConfirmedAsOfItsFinalPartsArrival(bool $sessionGone): void
    {
        $previousCluster = Hilos::$cluster;
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $states = $daemon->mountCollection();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($daemon);
        // Its answers have no socket to go to; a session between connections writes none.
        $session = new PeerNodeSession($daemon->peerServer, self::REMOTE_NODE, 'streamed', 'start', static function (): void {
        });
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($daemon);
        try {
            SignalDispatcherFixture::queue($daemon, static function (): Generator {
                for ($step = 0; $step < 512; $step++) {
                    yield;
                }
            });
            $parts = [];
            $remote = new RtSyncStreamChannel(
                static function (RtSyncStreamFrame $frame) use (&$parts): void {
                    $parts[] = $frame;
                },
                static function (): void {
                },
                static function (): void {
                },
            );
            $created = $daemon->rtSyncCreated('streamed');
            $this->assertInstanceOf(RtSyncSignalDataInterface::class, $created->data);
            $remote->send($created->data, self::REMOTE_NODE);
            while ($remote->pump(new RtWorkBudget())) {
            }
            $this->assertCount(1, $parts);
            $session->rtSyncStream()->receive($parts[0]);
            $this->assertNull($states->get(self::ROW_ID), 'The pump waits behind an older effect');

            $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
            if ($sessionGone) {
                unset($session);
            }
            for ($portion = 0; $portion < 32; $portion++) {
                $daemon->dispatch();
            }

            self::assertSame('streamed', $states->get(self::ROW_ID)?->name, 'The operation is applied');
            self::assertSame(self::FROZE_AT, RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID),
                'A loss noted after the final part arrived freezes what it wrote');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($daemon);
            $loop->close();
            Hilos::$cluster = $previousCluster;
        }
    }

    /**
     * The last reader of a collection going drops this node's copy of what linked nodes wrote of it:
     * the mesh stops streaming it here, and a copy nobody keeps current would be the stale first
     * answer of the next reader (HIL-1817). The rows of a node out of reach stay with their mark,
     * and so does a row this node wrote itself.
     */
    public function testTheLastReaderGoingDropsTheLinkedNodesRowsAndKeepsAFrozenAndAnOwnRow(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();
        $daemon->askForMissing();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->receiveFrom('node-c', $daemon->rtSyncCreated('Ada', self::NEIGHBOUR_ROW_ID));
        $daemon->noteNodeUnreachable('node-c', self::FROZE_AT);
        $daemon->writeOwnRow(self::OWN_ROW_ID, 'Hedy');

        $daemon->workerLinkClosed(DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX);
        $daemon->announceInterest();

        $this->assertFalse($collection->has(self::ROW_ID), 'A linked node\'s row is dropped with the last reader');
        $this->assertNull($daemon->getAgentManagerDaemon()->rtReplicaOriginMap()->nodeOfRow(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            self::ROW_ID,
        ), 'Its origin goes with it');
        $this->assertTrue($collection->has(self::NEIGHBOUR_ROW_ID), 'A row of a node out of reach stays');
        $this->assertSame(self::FROZE_AT, RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::NEIGHBOUR_ROW_ID));
        $this->assertTrue($collection->has(self::OWN_ROW_ID), 'A row this node wrote is its own');
    }

    /**
     * A link coming back drops what this node kept of that node's rows in a collection nothing here
     * reads any more: they stayed frozen only because the node was out of reach.
     */
    public function testALinkComingBackDropsItsFrozenRowsOfACollectionNotReadHere(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();
        $daemon->askForMissing();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->mesh->linked = [];
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $daemon->workerLinkClosed(DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX);
        $daemon->announceInterest();
        $this->assertTrue($collection->has(self::ROW_ID), 'Kept while its node is out of reach');

        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->noteNodeReachable(self::REMOTE_NODE);

        $this->assertFalse($collection->has(self::ROW_ID));
        $this->assertNull(RtStaleness::staleSince(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID));
    }

    /**
     * Another node claiming the rows a node out of reach wrote is the fact that the frozen copy will
     * never be kept current again: where nothing reads the collection, it is dropped.
     */
    public function testAClaimFromAnotherNodeDropsTheFrozenRowsItClaimsWhereNothingReadsThem(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();
        $daemon->askForMissing();
        $daemon->receive($daemon->rtSyncCreated('Grace'));
        $daemon->receive($daemon->rtSyncCreated('Ada', self::NEIGHBOUR_ROW_ID));
        $daemon->mesh->linked = [];
        $daemon->noteNodeUnreachable(self::REMOTE_NODE, self::FROZE_AT);
        $daemon->workerLinkClosed(DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX);
        $daemon->announceInterest();

        $claims = [new PeerRtClaimEntry('fleet:7', 'fleet', '7',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS], [], [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]])];
        $daemon->applyRemoteRtClaims('node-c', $claims, sourceCurrent: static fn(): bool => false);
        $this->assertTrue($collection->has(self::ROW_ID), 'A departed source cannot drop the frozen copy');
        $daemon->applyRemoteRtClaims('node-c', $claims, sourceCurrent: static fn(): bool => true);

        $this->assertFalse($collection->has(self::ROW_ID), 'The claimed row is dropped');
        $this->assertTrue($collection->has(self::NEIGHBOUR_ROW_ID), 'A row nobody claimed anew stays frozen');
    }

    /**
     * A collection this node starts reading waits for the answer of every node the announcement
     * reached; a node whose link closes is struck out instead, as nothing more comes from it.
     */
    public function testANewlyReadCollectionWaitsForTheAnswerOfEveryNodeTheAnnouncementReached(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE, 'node-c'];
        $confirmation = $daemon->getAgentManagerDaemon()->rtCopyConfirmation();

        $daemon->announceInterest();

        $this->assertSame([2], $daemon->mesh->announcementNumbers);
        $this->assertTrue($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));
        $this->assertFalse($confirmation->isAwaited(StateHilosSessionRotation::RT_COLLECTION), 'No snapshot hands the store over');
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $this->assertTrue($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));
        $daemon->noteNodeUnreachable('node-c', self::FROZE_AT, $daemon->mesh->session('node-c'));
        $this->assertFalse($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));
    }

    /**
     * On a mesh, a worker that takes a collection up before this node announced anything waits for
     * the answers of the first announcement like any later reader: until it, the copy is a copy of
     * nothing, and handing it over would make an empty first read look like an empty collection.
     */
    public function testAWorkerTakingACollectionUpBeforeTheFirstAnnouncementWaitsForItsAnswers(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        new ReflectionMethod(DaemonManager::class, 'attachReaderInterestEventLoop')->invoke($daemon);
        $confirmation = $daemon->getAgentManagerDaemon()->rtCopyConfirmation();
        $reader = DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX + 1;

        $this->assertFalse($confirmation->admits(DaemonManagerRtSyncPeerTestRtContext::ROWS, $reader, 1));
        $this->assertFalse($confirmation->admits(StateHilosSessionRotation::RT_COLLECTION, $reader, 1));

        $daemon->announceInterest();
        $this->assertSame([], $confirmation->takeWaitingWorkers(StateHilosSessionRotation::RT_COLLECTION),
            'A collection no snapshot hands over is handed to its reader on the first announcement');
        $this->assertTrue($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );

        $this->assertSame([], $confirmation->takeWaitingWorkers(DaemonManagerRtSyncPeerTestRtContext::ROWS),
            'The reader that waited is handed its first snapshot once the copy is confirmed');
        $this->assertTrue($confirmation->admits(DaemonManagerRtSyncPeerTestRtContext::ROWS, $reader + 1, 1));
    }

    /**
     * The move of the interest does not ask the holders about a collection whose copy waits for its
     * owners; once confirmed with no snapshot of any area, it is asked about.
     */
    public function testACollectionWaitingForAnswersIsAskedAboutOnlyOnceConfirmedWithNoSnapshot(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();

        $daemon->askForMissing();
        $this->assertSame([], $daemon->mesh->snapshotQueries);

        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $this->assertSame([[DaemonManagerRtSyncPeerTestRtContext::ROWS]], $daemon->mesh->snapshotQueries);
    }

    /** A handshake does not ask a holder while the collection still awaits its owner. */
    public function testAnInitialQuerySkipsACollectionWaitingForAnAnswer(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();

        $daemon->askOnHandshake(self::REMOTE_NODE);

        self::assertSame([], $daemon->mesh->snapshotQueriesByNode);
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testAnInitialHolderQueryWaitsForItsSessionAndTheOtherCopies(bool $late, bool $holderAnsweredFirst): void
    {
        $now = 10.0;
        $daemon = new DaemonManagerRtSyncPeerTestManager(static function () use (&$now): float {
            return $now;
        });
        $rows = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $collection = $daemon->mountCollection();
        $daemon->announceInterest();
        $daemon->mesh->linked = [self::REMOTE_NODE, 'node-c'];
        $holder = $daemon->mesh->session(self::REMOTE_NODE);
        $other = $daemon->mesh->session('node-c');
        $daemon->addressSourceInterest($holder, 2, [$rows], true);
        $daemon->addressSourceInterest($other, 2, [$rows], true);
        $empty = PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []);
        if ($holderAnsweredFirst) {
            $daemon->noteSourceInterestAnswered($holder, $empty);
        }
        $daemon->askOnHandshake(self::REMOTE_NODE);
        self::assertSame([], $daemon->mesh->snapshotQueriesByNode);

        if ($late) {
            $now = 40.0;
            new ReflectionProperty(PeerServer::class, 'rtSnapshotDeadlines')->getValue($daemon->peerServer)->advance();
        }
        $daemon->noteSourceInterestAnswered($holder, $empty);
        self::assertSame([], $daemon->mesh->snapshotQueriesByNode, 'The other copy still owes an answer');
        $daemon->noteSourceInterestAnswered($other, PeerSourceInterestAnsweredDTO::forVersion('node-c', 2, []));
        $daemon->noteSourceInterestAnswered($holder, $empty);

        self::assertSame([['nodeId' => self::REMOTE_NODE, 'collectionKeys' => [$rows]]], $daemon->mesh->snapshotQueriesByNode);
        self::assertSame([], $daemon->mesh->snapshotQueries);
        $daemon->applyRemoteRtReplicaOffer($holder, 'node-outside', $rows, [
            self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'The holder copy'],
        ]);
        self::assertTrue($collection->has(self::ROW_ID));
    }

    public function testAnExpiredCopyKeepsRowsAndWaitingWorkersUntilTheSecondOwnersLateAnswer(): void
    {
        $now = 10.0;
        $daemon = new DaemonManagerRtSyncPeerTestManager(static function () use (&$now): float {
            return $now;
        });
        $rows = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE, 'node-c'];
        $daemon->announceInterest();
        $worker = $daemon->workerServer->worker();
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue($worker, $daemon->getAgentManagerDaemon());
        $interest = static function (array $keys, int $announcement) use ($worker): void {
            new ReflectionMethod(WorkerClient::class, 'handleWorkerSourceInterestMessage')
                ->invoke($worker, new WorkerSourceInterestDTO($keys, [], $announcement));
        };
        $interest([], 2);
        $interest([$rows], 3);
        $daemon->receiveSnapshot($rows, [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'Ada']], [self::ROW_ID]);
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $confirmation = $daemon->getAgentManagerDaemon()->rtCopyConfirmation();
        $deadlines = new ReflectionProperty(PeerServer::class, 'rtSnapshotDeadlines')->getValue($daemon->peerServer);
        [$silent] = array_values(new ReflectionProperty(PeerRtSnapshotDeadlines::class, 'active')->getValue($deadlines));
        self::assertSame('node-c', $silent->nodeId);
        $daemon->workerServer->forgetFrames();

        $now = 15.0;
        $deadlines->advance();
        self::assertNull($silent->outcome);
        self::assertSame([], $worker->snapshotAnnouncements());
        $now = 39.999;
        $deadlines->advance();
        self::assertNull($silent->outcome);
        $now = 40.0;
        $deadlines->advance();
        self::assertSame(PeerRtSnapshotOutcome::TimedOut, $silent->outcome);
        self::assertSame([], $daemon->workerServer->frameTypes(), 'Expiry sends no worker message');
        self::assertSame([2], $daemon->mesh->announcementNumbers);
        self::assertTrue($collection->has(self::ROW_ID));
        self::assertFalse($confirmation->admits($rows, DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX + 1, 1));
        $interest([], 4);
        $interest([$rows], 5);
        $daemon->askOnHandshake('node-c');
        $daemon->askForMissing();
        self::assertSame([], $daemon->mesh->snapshotQueries);
        self::assertSame([], $daemon->mesh->snapshotQueriesByNode);
        $daemon->receiveOffer('node-c', ['from-holder' => ['id' => 'from-holder', 'name' => 'The holder copy']]);
        self::assertFalse($collection->has('from-holder'));
        self::assertSame([], $worker->snapshotAnnouncements());

        $daemon->receiveSnapshot(
            $rows,
            [self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Grace']],
            [self::NEIGHBOUR_ROW_ID],
            originNodeId: 'node-c',
        );
        self::assertSame([], $worker->snapshotAnnouncements(), 'Publication alone does not confirm the copy');
        $late = PeerSourceInterestAnsweredDTO::forVersion('node-c', 2, []);
        $daemon->noteSourceInterestAnswered($daemon->mesh->session('node-c'), $late);
        $daemon->noteSourceInterestAnswered($daemon->mesh->session('node-c'), $late);
        self::assertSame(PeerRtSnapshotOutcome::TimedOut, $silent->outcome);
        self::assertSame([5], $worker->snapshotAnnouncements());
        $delivered = $worker->streamed();
        self::assertSame([SignalTypeConstants::RT_SYNC_CREATED, self::NEIGHBOUR_ROW_ID], $delivered[0]);
        self::assertSame(DaemonManagerRtSyncPeerTestWorkerClient::SNAPSHOT, $delivered[1][0]);
        self::assertEqualsCanonicalizing([self::ROW_ID, self::NEIGHBOUR_ROW_ID], $delivered[1][1]);
        self::assertSame([[$rows]], $daemon->mesh->snapshotQueries);
    }

    /**
     * A holder's offer of a row its owner deleted does not come back while the copy waits for the
     * owner: written under the holder's name, it would survive the owner's snapshot.
     */
    public function testAHolderOfferDuringTheWaitDoesNotBringBackARowItsOwnerDeleted(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE, 'node-d'];
        $daemon->announceInterest();

        $daemon->receiveOffer('node-d', [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'deleted by its owner']]);
        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            [self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Ada']],
        );
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $daemon->noteSourceInterestAnswered($daemon->mesh->session('node-d'), PeerSourceInterestAnsweredDTO::forVersion('node-d', 2, []));

        $this->assertFalse($collection->has(self::ROW_ID));
        $this->assertTrue($collection->has(self::NEIGHBOUR_ROW_ID));
        $this->assertFalse($daemon->getAgentManagerDaemon()->rtCopyConfirmation()->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));
    }

    /**
     * A snapshot canceled here and asked for again keeps the copy waiting for its node, whatever
     * answer was already behind it: the same list is announced again under the next number, behind
     * the request, and the copy waits for the node's answer to that one. The next snapshot's
     * publication does not end the wait - nothing says which request it answers.
     */
    public function testACanceledSnapshotKeepsTheCopyWaitingUntilItsNodeAnswersTheAnnouncementBehindTheRequest(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();
        $daemon->receive($daemon->rtSyncCreated('before', 's1'));
        $daemon->staging = self::betweenParts(static function () use ($collection): void {
            $collection->remove('s1');
        });
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::rowsInParts());
        $daemon->staging = null;
        $confirmation = $daemon->getAgentManagerDaemon()->rtCopyConfirmation();

        $this->assertSame([2], $daemon->mesh->announcementNumbers, 'The repair does not republish the reader interest');
        $this->assertSame([1], $daemon->announcementsBeforeAsking, 'The request goes out ahead of the announcement');

        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $this->assertTrue($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));

        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::rowsInParts());
        $this->assertTrue($collection->has('s0'));
        $this->assertTrue($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS), 'The publication ends no wait');

        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forRepair(self::REMOTE_NODE, 1, false),
        );
        $this->assertFalse($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));
        $this->assertSame([[DaemonManagerRtSyncPeerTestRtContext::ROWS]], $daemon->mesh->snapshotQueries,
            'Confirmed for the first time, a snapshot published or not: its holders are asked');
    }

    /**
     * A copy confirmed for the first time asks its holders even when its owners' snapshots brought it
     * rows: the rows of a node whose link closed come from them alone. Of what a holder offers, a row a
     * node linked now wrote is passed over - that node brought its own, and the row may be one it
     * deleted since - and a row of the node out of reach lands.
     */
    public function testAFirstConfirmationAsksTheHoldersForTheRowsOfANodeOutOfReach(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE, 'node-x'];
        $daemon->announceInterest();
        $daemon->receiveSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            [self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Ada']],
        );
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $daemon->noteSourceInterestAnswered($daemon->mesh->session('node-x'), PeerSourceInterestAnsweredDTO::forVersion('node-x', 2, []));

        $this->assertSame([[DaemonManagerRtSyncPeerTestRtContext::ROWS]], $daemon->mesh->snapshotQueries,
            'Asked though the copy holds rows');
        $daemon->receiveOffer(self::REMOTE_NODE, [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'deleted by its owner']]);
        $daemon->receiveOffer('node-u', ['u1' => ['id' => 'u1', 'name' => 'Grace']]);
        $this->assertFalse($collection->has(self::ROW_ID), 'A row a linked node wrote comes from that node');
        $this->assertTrue($collection->has('u1'), 'A row of a node out of reach comes from its holders');
        $this->assertTrue($collection->has(self::NEIGHBOUR_ROW_ID));
    }

    /**
     * A node's snapshot speaks for that node's rows alone. One node hands over its own rows of the
     * collection, none by now; a linked co-owner short of an operation hands nothing over. Of what a
     * holder offers once the copy is confirmed, the co-owner's row lands - its holders are the one way
     * it comes here - and a row of the node whose snapshot was published is passed over: that node
     * brought its own, and the row may be one it deleted since.
     */
    public function testAHolderOfferOfALinkedNodeNoSnapshotCameFromLands(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE, 'node-y'];
        $daemon->announceInterest();
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, [], [self::ROW_ID]);
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $daemon->noteSourceInterestAnswered($daemon->mesh->session('node-y'), PeerSourceInterestAnsweredDTO::forVersion('node-y', 2, []));

        $this->assertSame([true], $daemon->snapshotAnswers, 'The empty snapshot of the node\'s own rows is published');
        $daemon->receiveOffer('node-y', ['y1' => ['id' => 'y1', 'name' => 'Grace']]);
        $daemon->receiveOffer(self::REMOTE_NODE, [self::ROW_ID => ['id' => self::ROW_ID, 'name' => 'deleted by its owner']]);
        $this->assertTrue($collection->has('y1'), 'A row of a linked node no snapshot came from lands');
        $this->assertFalse($collection->has(self::ROW_ID), 'A row of the node whose snapshot came is that node\'s word');
    }

    /**
     * The master marks the snapshot it hands a worker with the worker's interest report it answers:
     * the report that added the collection - once the copy is confirmed, though a later report came
     * meanwhile, or at once - and the last report it read from the worker when the worker asks for
     * another.
     */
    public function testTheSnapshotsAWorkerIsHandedNameTheReportTheyAnswer(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $worker = $daemon->workerServer->worker();
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue($worker, $daemon->getAgentManagerDaemon());
        $interest = static function (array $collectionKeys, int $announcement) use ($worker): void {
            new ReflectionMethod(WorkerClient::class, 'handleWorkerSourceInterestMessage')
                ->invoke($worker, new WorkerSourceInterestDTO($collectionKeys, [], $announcement));
        };
        $rows = DaemonManagerRtSyncPeerTestRtContext::ROWS;

        // The worker's first report, made as the manager was built, already named the rows.
        $interest([], 2);
        $interest([$rows], 3);
        $this->assertSame([3], $worker->snapshotAnnouncements(), 'Answered at once: before the first announcement nothing waits');
        $daemon->announceInterest();
        $interest([], 4);
        $interest([$rows], 5);
        $interest([$rows, DaemonManagerRtSyncPeerTestRtContext::SET_ROWS], 6);
        $this->assertSame([3], $worker->snapshotAnnouncements(), 'The worker waits with the copy');
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        new ReflectionMethod(WorkerClient::class, 'handleWorkerRtSnapshotRequestMessage')->invoke($worker, new WorkerRtSnapshotRequestDTO($rows));

        $this->assertSame([3, 5, 6], $worker->snapshotAnnouncements());
    }

    /**
     * A worker waiting with the copy is handed the writes of this node meanwhile, and the snapshot
     * it is handed once the copy is confirmed replaces what they left: so that snapshot carries
     * every write handed to the worker before it (HIL-1817). The answer that
     * confirms the copy is read while a write of a neighbouring worker is being delivered - it
     * is on the worker's stream already, and the master's effect turn comes before its next step.
     * A snapshot cut there without the row would sweep it from the worker for good: the writer
     * creates its row once and only updates it after, and an update of a row the worker does not
     * hold is passed over.
     */
    public function testAWriteHandedToAWaitingWorkerIsInTheSnapshotItIsHandedAfter(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->noteOwnAgent('fleet:7', [DaemonManagerRtSyncPeerTestRtContext::ROWS], [],
            [DaemonManagerRtSyncPeerTestRtContext::ROWS => [self::ROW_ID]]);
        $worker = $daemon->workerServer->worker();
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue($worker, $daemon->getAgentManagerDaemon());
        $interest = static function (array $collectionKeys, int $announcement) use ($worker): void {
            new ReflectionMethod(WorkerClient::class, 'handleWorkerSourceInterestMessage')
                ->invoke($worker, new WorkerSourceInterestDTO($collectionKeys, [], $announcement));
        };
        $daemon->announceInterest();
        $interest([], 2);
        $interest([DaemonManagerRtSyncPeerTestRtContext::ROWS], 3);
        $this->assertSame([], $worker->snapshotAnnouncements(), 'The worker waits with the copy');
        $worker->onOperation = static function () use ($daemon, $worker): void {
            $worker->onOperation = null;
            SignalDispatcherFixture::owner($daemon)->queueSignalEffect(static function (SignalDispatch $dispatch) use ($daemon): Generator {
                $daemon->noteSourceInterestAnswered(
                    $daemon->mesh->session(self::REMOTE_NODE),
                    PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
                    $dispatch,
                );
                yield;
            }, null);
            SignalDispatcherFixture::owner($daemon)->markReady();
        };

        $daemon->queueRtSyncCreated('Ada');
        $daemon->dispatch();

        $this->assertTrue($collection->has(self::ROW_ID), 'The write lands in the master copy');
        $this->assertSame(
            [[SignalTypeConstants::RT_SYNC_CREATED, self::ROW_ID], [DaemonManagerRtSyncPeerTestWorkerClient::SNAPSHOT, [self::ROW_ID]]],
            $worker->streamed(),
            'The snapshot cut behind the write carries its row',
        );
    }

    /**
     * A link closed while a snapshot of it is still being read lets go of the staging at once: what it
     * staged is canceled, nothing of the snapshot is published, and the node's offers of the collection,
     * passed over while its snapshot staged here, are applied again.
     */
    public function testALinkClosedInTheMiddleOfASnapshotCancelsItsStaging(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $receiver = $daemon->streamSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            self::rowsInParts(),
            RtSnapshotScope::whole(),
            static fn (RtSyncStreamSnapshot $snapshot, Closure $settled): Generator => $daemon->stageRemoteRtSnapshot(
                self::REMOTE_NODE,
                $snapshot,
                $settled,
                static function (): void {
                },
                static fn (bool $byLiveChange): bool => false,
            ),
            $daemon->wakeRtSyncStream(...),
            partsArriving: 1,
        );
        $offer = [self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Grace']];
        $daemon->receiveOffer(self::REMOTE_NODE, $offer);
        $this->assertFalse($collection->has(self::NEIGHBOUR_ROW_ID), 'The node\'s snapshot of the collection stages here');

        $receiver->close();

        $daemon->receiveOffer(self::REMOTE_NODE, $offer);
        $this->assertTrue($collection->has(self::NEIGHBOUR_ROW_ID), 'The staging was let go of when the link closed');
        $this->assertFalse($collection->has('s0'), 'Nothing of the snapshot is published');
        $this->assertFalse($receiver->isReading());
    }

    /**
     * A link closed before the head of a snapshot that reached it is read: the master's pass reads the
     * head all the same, hands the snapshot over and lets go of its staging, as the rest will never
     * come. Nothing of the snapshot is published.
     */
    public function testALinkClosedBeforeTheHeadOfASnapshotIsReadLetsItsStagingGo(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $heads = 0;
        $receiver = $daemon->streamSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            self::rowsInParts(),
            RtSnapshotScope::whole(),
            static function (RtSyncStreamSnapshot $snapshot, Closure $settled) use ($daemon, &$heads): Generator {
                ++$heads;

                return $daemon->stageRemoteRtSnapshot(
                    self::REMOTE_NODE,
                    $snapshot,
                    $settled,
                    static function (): void {
                    },
                    static fn (bool $byLiveChange): bool => false,
                );
            },
            static function (): void {
                // The master's pass does not come before the link closes.
            },
            partsArriving: 1,
        );

        $receiver->close();
        $this->assertSame(0, $heads, 'The head is still to be read');
        $daemon->wakeRtSyncStream($receiver);

        $this->assertSame(1, $heads, 'The part that arrived is read first');
        $daemon->receiveOffer(self::REMOTE_NODE, [self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Grace']]);
        $this->assertTrue($collection->has(self::NEIGHBOUR_ROW_ID), 'The staging was let go of');
        $this->assertFalse($collection->has('s0'), 'Nothing of the snapshot is published');
        $this->assertFalse($receiver->isReading());
    }

    /**
     * A link closed while a part of a snapshot it received is still unread: the master's pass reads the
     * part into the staging first, and lets go of the staging then. Nothing of the snapshot is published,
     * the rows of the late part neither.
     */
    public function testALinkClosedWithAPartOfASnapshotUnreadLetsItsStagingGoOnceThePartIsRead(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $passes = 1;
        $receiver = $daemon->streamSnapshot(
            DaemonManagerRtSyncPeerTestRtContext::ROWS,
            self::rowsInParts(),
            RtSnapshotScope::whole(),
            static fn (RtSyncStreamSnapshot $snapshot, Closure $settled): Generator => $daemon->stageRemoteRtSnapshot(
                self::REMOTE_NODE,
                $snapshot,
                $settled,
                static function (): void {
                },
                static fn (bool $byLiveChange): bool => false,
            ),
            static function (RtSyncStreamChannel $channel) use ($daemon, &$passes): void {
                // The master's pass reads the head; the next part arrives before the next pass.
                if ($passes-- > 0) {
                    $daemon->wakeRtSyncStream($channel);
                }
            },
            partsArriving: 2,
        );
        $offer = [self::NEIGHBOUR_ROW_ID => ['id' => self::NEIGHBOUR_ROW_ID, 'name' => 'Grace']];
        $daemon->receiveOffer(self::REMOTE_NODE, $offer);
        $this->assertFalse($collection->has(self::NEIGHBOUR_ROW_ID), 'The node\'s snapshot of the collection stages here');
        $this->assertTrue($receiver->isReading(), 'The second part waits to be read');

        $receiver->close();
        $daemon->wakeRtSyncStream($receiver);

        $daemon->receiveOffer(self::REMOTE_NODE, $offer);
        $this->assertTrue($collection->has(self::NEIGHBOUR_ROW_ID), 'The staging was let go of once the part was read');
        $this->assertFalse($collection->has('s0'), 'Nothing of the snapshot is published');
        $this->assertFalse($collection->has('s2'), 'The rows of the late part neither');
        $this->assertFalse($receiver->isReading());
    }

    /**
     * A copy awaiting a node again for the snapshot it asked for after a cancellation is not ended by
     * the next one given up - the second cancellation in a row by a write here, a row refused by its
     * validator, a snapshot lost before its end, a row an agent here owns wholly, the whole collection
     * an agent here owns: the node writes its answer to the announcement behind the request after
     * that snapshot all the same, and the answer ends the wait. A reader that took the collection up
     * meanwhile is handed its first snapshot then. The second cancellation in a row asks for nothing
     * and announces nothing.
     *
     * @param string $givenUp How the next snapshot is given up
     * @throws InvalidArgumentException When the signal name is empty
     */
    #[TestWith(['canceled again'])]
    #[TestWith(['refused'])]
    #[TestWith(['lost'])]
    #[TestWith(['owned here'])]
    #[TestWith(['owned here wholly'])]
    public function testAWaitReopenedForASnapshotGivenUpEndsWithTheAnswerBehindTheRequest(string $givenUp): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        $daemon->mesh->linked = [self::REMOTE_NODE];
        $daemon->announceInterest();
        $daemon->receive($daemon->rtSyncCreated('before', 's1'));
        $daemon->staging = self::betweenParts(static function () use ($collection): void {
            $collection->remove('s1');
        });
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::rowsInParts());
        $daemon->staging = null;
        $confirmation = $daemon->getAgentManagerDaemon()->rtCopyConfirmation();
        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forVersion(self::REMOTE_NODE, 2, []),
        );
        $reader = DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX + 1;
        $this->assertFalse($confirmation->admits(DaemonManagerRtSyncPeerTestRtContext::ROWS, $reader, 1), 'The new reader waits');

        $rows = self::rowsInParts();
        if ($givenUp === 'canceled again') {
            $daemon->receive($daemon->rtSyncCreated('again', 's2'));
            $daemon->staging = self::betweenParts(static function () use ($collection): void {
                $collection->remove('s2');
            });
            $daemon->asksAgain = false;
        } elseif ($givenUp === 'refused') {
            // A name the owner's copy holds as text and that reaches this node as a number: its validator refuses it.
            $rows['refused'] = ['id' => 'refused', 'name' => 'not a number'];
            $daemon->rewritesParts = static fn (RtSyncStreamFrame $part): RtSyncStreamFrame => RtSyncStreamFrame::part(
                $part->streamId,
                $part->sequence,
                $part->part,
                $part->final,
                str_replace('"not a number"', '7', $part->data),
            );
        } elseif ($givenUp === 'lost') {
            $daemon->staging = static function (Generator $staging, RtSyncStreamSnapshot $snapshot): Generator {
                while ($staging->valid()) {
                    $work = $staging->current();
                    if ($work instanceof RtWork && $work->bytes > 0 && !$snapshot->isWhole()) {
                        // What the link's stream does when a later part of the snapshot does not read.
                        $snapshot->lose();
                    }
                    $staging->send(yield $work);
                }
            };
        } elseif ($givenUp === 'owned here') {
            $daemon->noteOwnAgent('owner', [DaemonManagerRtSyncPeerTestRtContext::ROWS], [], [DaemonManagerRtSyncPeerTestRtContext::ROWS => ['s2']]);
        } else {
            $daemon->noteOwnAgent('owner', [DaemonManagerRtSyncPeerTestRtContext::ROWS]);
        }
        $daemon->receiveSnapshot(DaemonManagerRtSyncPeerTestRtContext::ROWS, $rows);

        $this->assertNotContains(true, $daemon->snapshotAnswers, 'Neither snapshot is published');
        $this->assertSame($givenUp === 'canceled again' ? [true, true] : [true], $daemon->snapshotsAskedAgain);
        $this->assertSame([2], $daemon->mesh->announcementNumbers, 'The repair does not republish the reader interest');
        $this->assertTrue($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS), 'No snapshot given up ends the wait');
        $this->assertFalse($confirmation->admits(DaemonManagerRtSyncPeerTestRtContext::ROWS, $reader + 1, 1));

        $daemon->noteSourceInterestAnswered(
            $daemon->mesh->session(self::REMOTE_NODE),
            PeerSourceInterestAnsweredDTO::forRepair(self::REMOTE_NODE, 1, false),
        );
        $this->assertFalse($confirmation->isAwaited(DaemonManagerRtSyncPeerTestRtContext::ROWS));
        $this->assertSame([], $confirmation->takeWaitingWorkers(DaemonManagerRtSyncPeerTestRtContext::ROWS),
            'The readers that waited were handed their first snapshot');
        $this->assertTrue($confirmation->admits(DaemonManagerRtSyncPeerTestRtContext::ROWS, $reader + 2, 1));
    }

    /**
     * An announcement is answered behind the snapshots of the collections it added, and of those only;
     * one that added nothing is answered all the same.
     */
    public function testAnAnnouncementIsAnsweredBehindTheSnapshotsOfWhatItAdded(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(
            'owner',
            [DaemonManagerRtSyncPeerTestRtContext::ROWS],
        ));
        $daemon->writeOwnRow(self::OWN_ROW_ID, 'Hedy');

        $daemon->answerSourceInterest($daemon->mesh->session(self::REMOTE_NODE), ['elsewhere'], 4);
        $this->assertSame([], $daemon->mesh->snapshots, 'A collection the announcement did not add is not handed over');
        $daemon->answerSourceInterest($daemon->mesh->session(self::REMOTE_NODE), [DaemonManagerRtSyncPeerTestRtContext::ROWS], 5);

        $this->assertCount(1, $daemon->mesh->snapshots);
        $this->assertSame([[self::REMOTE_NODE, 4, []], [self::REMOTE_NODE, 5, []]], $daemon->mesh->interestAnswers);
    }

    public function testTheProducerAnswersForEmptyAndRefusedAreasInSnapshotOrder(): void
    {
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $daemon->mountCollection();
        $daemon->mountSetCollection();
        $rows = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $sets = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $empty = 'readWithoutAnOwner';
        $daemon->noteOwnAgent('owner', [$rows, $sets]);
        $daemon->writeOwnRow(self::OWN_ROW_ID, 'Hedy');
        $daemon->mesh->refusedSnapshotCollection = $sets;
        $session = $daemon->mesh->session(self::REMOTE_NODE);

        $daemon->answerSourceInterest($session, [$rows, $sets, $empty], 4);
        $daemon->answerRtSnapshotRequest($session, $empty, 1);
        $daemon->answerRtSnapshotRequest($session, $sets, 2);

        self::assertEquals([
            $rows,
            PeerSourceInterestAnsweredDTO::forVersion(self::LOCAL_NODE, 4, [$sets]),
            PeerSourceInterestAnsweredDTO::forRepair(self::LOCAL_NODE, 1, false),
            PeerSourceInterestAnsweredDTO::forRepair(self::LOCAL_NODE, 2, true),
        ], $daemon->mesh->snapshotDelivery);
    }

    /**
     * An operation the linked node streamed before it heard this node stopped reading the collection
     * is answered applied and not applied: the copy here is being dropped.
     */
    public function testAnOperationOfACollectionThisNodeNoLongerReadsIsAnsweredAndNotApplied(): void
    {
        $previousCluster = Hilos::$cluster;
        $daemon = new DaemonManagerRtSyncPeerTestManager();
        $collection = $daemon->mountCollection();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($daemon);
        try {
            PeerSourceInterestFrames::publish($daemon->peerServer, ['elsewhere'], []);
            $signal = $daemon->rtSyncCreated('late');
            $this->assertInstanceOf(RtSyncSignalDataInterface::class, $signal->data);
            $answers = [];

            $daemon->peerServer->onRtSyncStreamReceived(
                self::REMOTE_NODE,
                RtSyncStreamOperation::fromSignalData($signal->data, 1, self::REMOTE_NODE),
                static function (bool $applied) use (&$answers): void {
                    $answers[] = $applied;
                },
            );

            $this->assertSame([true], $answers);
            $this->assertFalse($collection->has(self::ROW_ID));
        } finally {
            Hilos::$cluster = $previousCluster;
        }
    }

    /**
     * @param DaemonManagerRtSyncPeerTestManager $daemon Real local sink and retained source FIFO
     * @param string $door RT source door to exercise
     * @param string $name Accepted row content
     * @param bool $existing Whether a delta updates an existing row
     */
    private function acceptRtFrame(
        DaemonManagerRtSyncPeerTestManager $daemon,
        string $door,
        string $name,
        bool $existing,
    ): void {
        $rows = [self::ROW_ID => ['id' => self::ROW_ID, 'name' => $name]];
        if ($door === 'snapshot') {
            $daemon->streamSnapshot(
                DaemonManagerRtSyncPeerTestRtContext::ROWS,
                $rows,
                RtSnapshotScope::whole(),
                static fn (RtSyncStreamSnapshot $snapshot, Closure $settled, ?object $receipt): ?Generator
                    => $daemon->peerServer->onRtSyncStreamReceived(self::REMOTE_NODE, $snapshot, $settled),
                $daemon->wakeRtSyncStream(...),
                static fn (): RtReplicaConfirmation => $daemon->captureRtSyncReceipt(self::REMOTE_NODE),
            );
        } elseif ($door === 'offer') {
            $daemon->receiveOffer(self::REMOTE_NODE, $rows);
        } else {
            $signal = $existing ? new SignalDTO(new SignalSource(SignalSource::RT), new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                new SignalName(SignalConstants::RT_SYNC_UPDATED),
                new RtSyncUpdatedSignalData(DaemonManagerRtSyncPeerTestRtContext::ROWS, self::ROW_ID, ['name' => $name]))
                : $daemon->rtSyncCreated($name);
            $this->assertInstanceOf(RtSyncSignalDataInterface::class, $signal->data);
            $daemon->peerServer->onRtSyncStreamReceived(
                self::REMOTE_NODE,
                RtSyncStreamOperation::fromSignalData($signal->data, 1, self::REMOTE_NODE),
                static function (): void {
                },
            );
        }
    }

    /**
     * Rows of an area too large for one part of the stream: a snapshot of them arrives in several.
     *
     * @param ?string $ownerId Set every row stands in, null for rows of the collection with no sets
     * @return array<string, array<string, mixed>> Rows by state id, as the owner holds them
     */
    private static function rowsInParts(?string $ownerId = null): array
    {
        $rows = [];
        foreach (['s0', 's1', 's2', 's3'] as $position => $stateId) {
            $rows[$stateId] = ['id' => $stateId, ...($ownerId === null ? [] : ['ownerId' => $ownerId]),
                'name' => str_repeat((string)$position, intdiv(RtSyncStreamFrame::MAX_PART_BYTES, 2))];
        }

        return $rows;
    }

    /**
     * A staging that lets something happen on this node once between two parts of its snapshot: at
     * its first step after it took rows in, while the snapshot's later parts are still to come.
     *
     * @param Closure(): void $act What happens on this node meanwhile
     * @return Closure(Generator, RtSyncStreamSnapshot): Generator Wraps the staging
     */
    private static function betweenParts(Closure $act): Closure
    {
        return static function (Generator $staging, RtSyncStreamSnapshot $snapshot) use ($act): Generator {
            $acted = false;
            while ($staging->valid()) {
                $work = $staging->current();
                if (!$acted && $work instanceof RtWork && $work->bytes > 0 && !$snapshot->isWhole()) {
                    $acted = true;
                    $act();
                }
                $staging->send(yield $work);
            }
        };
    }
}

/**
 * Daemon manager whose mesh and worker pool are stand-ins, with the private announce step and
 * the signal drain around it reachable from a test.
 */
final class DaemonManagerRtSyncPeerTestManager extends DaemonManager
{
    /** The stand-in mesh every announcement is written to */
    public readonly DaemonManagerRtSyncPeerTestMesh $mesh;

    /** The stand-in worker pool a replica is handed to */
    public readonly DaemonManagerRtSyncPeerTestWorkerServer $workerServer;

    /** The peer server the dispatch pass is meant to find among the registered servers */
    public readonly PeerServer $peerServer;

    /** @var list<?RtSyncMesh> Port the announce step was handed, once per call */
    public array $announcedThrough = [];

    /** @var list<string> Nodes the mesh reports as departed */
    public array $departedNodes = [];

    /** @var list<bool> Answers the stagings of received snapshots gave, in order */
    public array $snapshotAnswers = [];

    /** @var list<int> Frames the workers had been written when a staging lifted the link's holds, once per lift */
    public array $recoveredAfterFrames = [];

    /** @var list<bool> Requests the stagings made for another snapshot, each telling whether a live change canceled its own */
    public array $snapshotsAskedAgain = [];

    /** @var list<int> Announcements made to the mesh when each of those requests was made, in order */
    public array $announcementsBeforeAsking = [];

    /** @var ?Closure(Generator, RtSyncStreamSnapshot): Generator Wraps the staging of the next received snapshots, null to leave it */
    public ?Closure $staging = null;

    /** Whether the link asks for another snapshot when a staging asks it to, as a link that is not contested does */
    public bool $asksAgain = true;

    /** @var ?Closure(RtSyncStreamFrame): RtSyncStreamFrame Rewrites each part of the next snapshots on its way, null to leave it */
    public ?Closure $rewritesParts = null;

    /** @param ?Closure(): float $rtSnapshotNow Controlled clock of the master, when a test needs it */
    public function __construct(?Closure $rtSnapshotNow = null)
    {
        parent::__construct();

        $this->mesh = new DaemonManagerRtSyncPeerTestMesh($this);
        $this->workerServer = new DaemonManagerRtSyncPeerTestWorkerServer();
        $this->workerServer->addWorker();
        $this->registerServer($this->workerServer);
        // A frame goes to the workers that read the collection, so a pool whose worker never said
        // what it reads would receive nothing at all - and every case below would pass for the
        // wrong reason. This is that worker's report, in the shape its own link would deliver.
        $this->workerReads(DaemonManagerRtSyncPeerTestRtContext::ROWS, StateHilosSessionRotation::RT_COLLECTION);

        $this->peerServer = new PeerServer(
            '127.0.0.1',
            0,
            NodeIdentity::of(DaemonManagerRtSyncPeerTest::LOCAL_NODE, 'Node ' . DaemonManagerRtSyncPeerTest::LOCAL_NODE, NodeRole::Master, []),
            [],
            PeerTestTls::unread(),
            PeerTestMarkers::shared(),
            rtSnapshotNow: $rtSnapshotNow,
        );
        $this->registerServer($this->peerServer);
    }

    /**
     * Records what the one worker of this pool reads, as its own report to the master would.
     *
     * Replacement and not a delta, because that is what the report is: the list a worker sends is
     * everything it reads, so calling this again says what the worker reads NOW.
     *
     * @param string ...$collectionKeys RT collections that worker reads
     */
    public function workerReads(string ...$collectionKeys): void
    {
        $this->getAgentManagerDaemon()->handleSourceInterest(
            new WorkerSourceInterestDTO(array_values($collectionKeys), [], 1),
            DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX,
        );
    }

    /**
     * Records what a SECOND worker of this pool reads, so the union has two holders behind it.
     *
     * No client stands behind this index, and none is wanted: what the cases using it are about
     * is what the node announces to the mesh, which is the map's business and not the pool's.
     *
     * @param string ...$collectionKeys RT collections that worker reads
     */
    public function anotherWorkerReads(string ...$collectionKeys): void
    {
        $this->getAgentManagerDaemon()->handleSourceInterest(
            new WorkerSourceInterestDTO(array_values($collectionKeys), [], 1),
            DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX + 1,
        );
    }

    /**
     * Drops what one worker of this pool read, as the closing of its link would.
     *
     * @param int $workerIndex Index of the worker whose link closed
     */
    public function workerLinkClosed(int $workerIndex): void
    {
        $this->getAgentManagerDaemon()->releaseReaderInterestOfWorker($workerIndex);
    }

    /**
     * Runs the loop step that tells the mesh what this node reads.
     */
    public function announceInterest(): void
    {
        $this->announceReaderInterest($this->mesh);
    }

    /**
     * Runs the loop step that asks the mesh for what this node reads and holds nothing of.
     */
    public function askForMissing(): void
    {
        $this->askRtSnapshotsForMissingCollections($this->mesh);
    }

    /**
     * Asks one node for what this one is missing, the way a completed handshake does.
     *
     * @param string $nodeId Node being asked
     */
    public function askOnHandshake(string $nodeId): void
    {
        $this->askRtSnapshotsFromNode($this->mesh->session($nodeId));
    }

    /**
     * Answers another node's request, the way an arriving frame does.
     *
     * @param string $nodeId Node that asked
     * @param list<string> $collectionKeys RT collections it asked about
     */
    public function answerQuery(string $nodeId, array $collectionKeys): void
    {
        $session = $this->mesh->session($nodeId);
        $work = function () use ($session, $collectionKeys): Generator {
            yield;
            yield from $this->answerRtSnapshotQuery($session, $collectionKeys);
        };
        if (SignalDispatcherFixture::owner($this)->isAttached()) {
            SignalDispatcherFixture::queue($this, $work);
            return;
        }
        foreach ($work() as $_) {
        }
    }

    /**
     * Applies an offer of rows the way an arriving frame does.
     *
     * @param string $originNodeId Node that wrote the rows
     * @param array<string, array<string, mixed>> $rows Rows by state id
     * @param string $collectionKey RT collection the rows belong to
     */
    public function receiveOffer(
        string $originNodeId,
        array $rows,
        string $collectionKey = DaemonManagerRtSyncPeerTestRtContext::ROWS,
    ): void {
        $this->applyRemoteRtReplicaOffer($this->mesh->session('node-c'), $originNodeId, $collectionKey, $rows);
    }

    /**
     * Mounts the runtime of this node and hands back the collection these cases replicate.
     *
     * The collection is taken from the context that built it rather than looked up by key:
     * reaching backing RT state from outside `Runtime/` is what the RT-STATE-REACH guard
     * refuses, and a test is no exception to it.
     *
     * @return DaemonManagerRtSyncPeerTestStates Empty collection a replica is applied to
     */
    public function mountCollection(): DaemonManagerRtSyncPeerTestStates
    {
        return $this->mountRuntime()->rows;
    }

    /**
     * Mounts the runtime of this node and hands back the collection cut into sets by its owner.
     *
     * @return DaemonManagerRtSyncPeerTestSetStates Collection whose rows name the set they are in
     */
    public function mountSetCollection(): DaemonManagerRtSyncPeerTestSetStates
    {
        return $this->mountRuntime()->setRows;
    }

    /**
     * Mounts the runtime of this node and hands back the framework store a master co-writes.
     *
     * The real collection rather than a stand-in keyed like it: what the cases around it turn on
     * is which collection the frames name, and naming it any other way would prove the exemption
     * for a key that does not exist.
     *
     * @return HilosSessionRotations Empty rotation store, as a node carrying sessions holds it
     */
    public function mountRotationStore(): HilosSessionRotations
    {
        return $this->mountRuntime()->rotations;
    }

    /**
     * Builds the RT sync fact these cases travel, as the runtime of the owning node produces it.
     *
     * @param string $name Row label the fact carries
     * @param string $stateId Row the fact is about
     * @return SignalDTO Signal announcing that row
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function rtSyncCreated(string $name, string $stateId = DaemonManagerRtSyncPeerTest::ROW_ID): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::RT),
            new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
            new SignalName(SignalConstants::RT_SYNC_CREATED),
            new RtSyncCreatedSignalData(
                DaemonManagerRtSyncPeerTestRtContext::ROWS,
                $stateId,
                [
                    DaemonManagerRtSyncPeerTestState::id => $stateId,
                    DaemonManagerRtSyncPeerTestState::name => $name,
                ],
            ),
        );
    }

    /**
     * Builds the fact the owner of a set announces about one row of the collection cut into sets.
     *
     * @param string $stateId Row the fact is about
     * @param string $ownerId Set the row is in
     * @param string $name Row label the fact carries
     * @return SignalDTO Signal announcing that row
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function rtSyncCreatedInSet(string $stateId, string $ownerId, string $name): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::RT),
            new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
            new SignalName(SignalConstants::RT_SYNC_CREATED),
            new RtSyncCreatedSignalData(
                DaemonManagerRtSyncPeerTestRtContext::SET_ROWS,
                $stateId,
                [
                    DaemonManagerRtSyncPeerTestSetState::id => $stateId,
                    DaemonManagerRtSyncPeerTestSetState::ownerId => $ownerId,
                    DaemonManagerRtSyncPeerTestSetState::name => $name,
                ],
            ),
        );
    }

    /**
     * Builds the fact the owning node produces when it drops the row these cases sync.
     *
     * @param string $stateId Row the fact is about
     * @return SignalDTO Signal announcing that the row is gone
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function rtSyncDeleted(string $stateId = DaemonManagerRtSyncPeerTest::ROW_ID): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::RT),
            new SignalType(SignalTypeConstants::RT_SYNC_DELETED),
            new SignalName(SignalConstants::RT_SYNC_DELETED),
            new RtSyncDeletedSignalData(DaemonManagerRtSyncPeerTestRtContext::ROWS, $stateId),
        );
    }

    /**
     * Builds the fact a master produces when a handshake spends a rotation ticket.
     *
     * @param string $ticket One-time ticket the handshake traded
     * @return SignalDTO Signal announcing that the rotation row is gone
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function rotationBurned(string $ticket): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::RT),
            new SignalType(SignalTypeConstants::RT_SYNC_DELETED),
            new SignalName(SignalConstants::RT_SYNC_DELETED),
            new RtSyncDeletedSignalData(StateHilosSessionRotation::RT_COLLECTION, $ticket),
        );
    }

    /**
     * Builds the fact a master produces when it writes its own node's freeze row.
     *
     * @return SignalDTO Signal announcing this node's protected-mode state
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function protectedModeFrozen(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::RT),
            new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
            new SignalName(SignalConstants::RT_SYNC_UPDATED),
            new RtSyncUpdatedSignalData(
                StateProtectedModeRuntime::RT_ITEM,
                StateProtectedModeRuntime::ID,
                [StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_ACTIVE],
            ),
        );
    }

    /**
     * Queues an RT write made on this node, the way the runtime does.
     *
     * @param string $name Row label the write carries
     * @throws InvalidArgumentException When the signal name is empty
     */
    public function queueRtSyncCreated(string $name): void
    {
        $signal = $this->rtSyncCreated($name);
        Hilos::$sr->queueSignal(
            signalSource: $signal->signalSource,
            signalType: $signal->signalType,
            signalName: $signal->signalName,
            signalData: $signal->data,
        );
    }

    /**
     * Runs the loop step that dispatches whatever is queued.
     *
     * @throws AgentException When routing a queued signal fails
     */
    public function dispatch(): void
    {
        $drain = Closure::bind(
            static function (DaemonManager $daemon): void {
                $daemon->rtWork->beginPass();
                $daemon->dispatchSignals();
            },
            null,
            DaemonManager::class,
        );

        $drain($this);
    }

    /**
     * Offers one signal to the mesh, skipping the rest of the dispatch pass.
     *
     * @param SignalDTO $signal Signal the announce step judges
     */
    public function announce(SignalDTO $signal): void
    {
        $this->broadcastRtSyncToPeers($this->mesh, $signal);
    }

    /**
     * Offers one signal to the announce step of a node that has no mesh at all.
     *
     * @param SignalDTO $signal Signal the announce step judges
     */
    public function announceWithoutMesh(SignalDTO $signal): void
    {
        $this->broadcastRtSyncToPeers(null, $signal);
    }

    /**
     * Records an agent of this node as the truth source of some collections, as its worker
     * reports after the agent's onStart.
     *
     * @param string $agentId Agent that registered here
     * @param list<string> $collectionKeys RT collections it owns
     * @param list<string> $partialCollectionKeys Those of them it owns with only part of the operations
     * @param array<string, list<string>> $keysByCollection Those of them it claimed by key, and the keys
     * @param array<string, string> $setKeyByCollection Those of them it claimed by a set, and the set key of each
     */
    public function noteOwnAgent(
        string $agentId,
        array $collectionKeys,
        array $partialCollectionKeys = [],
        array $keysByCollection = [],
        array $setKeyByCollection = [],
    ): void {
        $this->agentManagerDaemon->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(
            $agentId,
            $collectionKeys,
            $partialCollectionKeys,
            $keysByCollection,
            $setKeyByCollection,
        ));
    }

    /**
     * What this node would report to the leader, as the claim frame carries it.
     *
     * @return list<PeerRtClaimEntry> One entry per agent of this node that owns anything
     */
    public function ownClaims(): array
    {
        return $this->agentManagerDaemon->rtNodeSourceMap()->claims();
    }

    /**
     * Runs the loop step that offers this node's RT state when its ownership has changed.
     */
    public function offerOnOwnershipChange(): void
    {
        $this->offerRtSnapshotsOnOwnershipChange($this->mesh);
    }

    /** Publishes the claims from the current source reports. */
    public function publishClaims(): void
    {
        $this->sendRtClaims($this->mesh);
    }

    /**
     * Delivers a replica the way a handshaked link does.
     *
     * @param SignalDTO $signal RT sync fact another node announced
     * @param bool $partialOwner Whether the announcing node marked itself a partial owner
     */
    public function receive(SignalDTO $signal, bool $partialOwner = false): void
    {
        $this->receiveFrom(DaemonManagerRtSyncPeerTest::REMOTE_NODE, $signal, $partialOwner);
    }

    /**
     * Delivers a replica the way a handshaked link to a NAMED node does.
     *
     * The fleet cases need a second remote owner writing rows of the same collection, which is
     * the arrangement ownership by keys allows (HIL-589) and the one a per-collection mark would
     * get wrong.
     *
     * @param string $originNodeId Node the write happened on
     * @param SignalDTO $signal RT sync fact that node announced
     * @param bool $partialOwner Whether the announcing node marked itself a partial owner
     */
    public function receiveFrom(string $originNodeId, SignalDTO $signal, bool $partialOwner = false): void
    {
        $this->applyRemoteRtSync(
            $originNodeId,
            $signal->signalType->getType(),
            $signal,
            $partialOwner,
        );
    }

    /**
     * Delivers the area of a collection the node that owns it hands over: a snapshot cut of the
     * owner's copy and streamed to this node's staging, the whole collection unless rows or sets
     * are named.
     *
     * @param string $collectionKey RT collection the owner hands over
     * @param array<string, array<string, mixed>> $rows Rows by state id, as the owner holds them
     * @param list<string> $scopeKeys Rows the owner speaks for; empty when it hands over the collection
     * @param list<string> $scopeSetKeys Sets the owner speaks for; empty when it hands over the collection or rows
     * @param string $originNodeId Node that owns the area and streams it
     */
    public function receiveSnapshot(
        string $collectionKey,
        array $rows,
        array $scopeKeys = [],
        array $scopeSetKeys = [],
        string $originNodeId = DaemonManagerRtSyncPeerTest::REMOTE_NODE,
    ): void
    {
        $this->streamSnapshot(
            $collectionKey,
            $rows,
            match (true) {
                $scopeKeys !== [] => RtSnapshotScope::rows($scopeKeys),
                $scopeSetKeys !== [] => RtSnapshotScope::sets($scopeSetKeys),
                default => RtSnapshotScope::whole(),
            },
            fn (RtSyncStreamSnapshot $snapshot, Closure $settled): Generator => ($this->staging ?? static fn (Generator $staging) => $staging)(
                $this->stageRemoteRtSnapshot(
                    $originNodeId,
                    $snapshot,
                    function (bool $applied) use ($settled): void {
                        $this->snapshotAnswers[] = $applied;
                        $settled($applied);
                    },
                    function (): void {
                        $this->recoveredAfterFrames[] = count($this->workerServer->frameTypes());
                    },
                    function (bool $byLiveChange) use ($originNodeId, $collectionKey): bool {
                        $this->snapshotsAskedAgain[] = $byLiveChange;
                        $this->announcementsBeforeAsking[] = count($this->mesh->announcementNumbers);
                        if ($this->asksAgain) {
                            $session = $this->mesh->session($originNodeId);
                            $session->requestRtSnapshotAgain($collectionKey, $byLiveChange);
                            $this->noteRtSnapshotRepair($session, $collectionKey, count($this->snapshotsAskedAgain));
                        }

                        return $this->asksAgain;
                    },
                ),
                $snapshot,
            ),
        );
    }

    /**
     * Cuts a snapshot of rows the owner holds in a runtime of its own and streams it to a receiving
     * end here, part by part, every answer handed back to the sending end.
     *
     * @param string $collectionKey RT collection the owner hands over
     * @param array<string, array<string, mixed>> $rows Rows by state id, as the owner holds them
     * @param RtSnapshotScope $scope Area the owner hands over
     * @param Closure(RtSyncStreamSnapshot, Closure(bool): void, ?object): ?Generator $deliver Receiving host
     * @param ?Closure(RtSyncStreamChannel): void $wake Pump of the receiving end; null pumps at once
     * @param ?Closure(): ?object $receipt Receipt the receiving end takes of the final part
     * @param ?int $partsArriving How many parts reach the receiving end, null for all of them
     * @return RtSyncStreamChannel The receiving end
     */
    public function streamSnapshot(
        string $collectionKey,
        array $rows,
        RtSnapshotScope $scope,
        Closure $deliver,
        ?Closure $wake = null,
        ?Closure $receipt = null,
        ?int $partsArriving = null,
    ): RtSyncStreamChannel {
        $here = Hilos::$rt;
        $owner = new DaemonManagerRtSyncPeerTestRtContext();
        $owner->configure();
        Hilos::$rt = $owner;
        RtSnapshot::replace($collectionKey, $rows);
        $parts = [];
        $sender = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$parts): void {
                $parts[] = $frame;
            },
            static fn (): null => null,
        );
        $sender->sendSnapshot($collectionKey, $scope, DaemonManagerRtSyncPeerTest::REMOTE_NODE, !$scope->isWhole());
        Hilos::$rt = $here;
        $receiver = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use ($sender): void {
                $sender->receive($frame);
            },
            $deliver,
            $wake,
            null,
            $receipt,
        );
        while ($parts !== []) {
            foreach (array_splice($parts, 0) as $part) {
                if ($partsArriving !== null && $partsArriving-- === 0) {
                    return $receiver;
                }
                $receiver->receive($this->rewritesParts === null ? $part : ($this->rewritesParts)($part));
            }
        }

        return $receiver;
    }

    /**
     * Drives the ownership snapshot path against the recording mesh.
     *
     * @param string $nodeId Node this one can now reach
     */
    public function sendOwnedSnapshots(string $nodeId): void
    {
        $this->sendRtSnapshotsToNode($this->mesh, $this->mesh->session($nodeId));
    }

    /**
     * What this node has written down about where its replicas came from.
     *
     * @return RtReplicaOriginMap Origin map as the frames received so far have filled it
     */
    public function originMap(): RtReplicaOriginMap
    {
        return $this->agentManagerDaemon->rtReplicaOriginMap();
    }

    /**
     * Puts one row into the collection under test as an agent of THIS node would have.
     *
     * A locally written row is what the freezing cases are judged against: no remote node stands
     * behind it, so no dropped link may touch it. Put there directly and not through a frame,
     * because a frame is precisely what would make it a replica.
     *
     * @param string $stateId Row to write
     * @param string $name Row label to write
     * @throws InvalidFormatException When the row is missing a field it is built from
     */
    public function writeOwnRow(string $stateId, string $name): void
    {
        $this->mountCollection()->add(DaemonManagerRtSyncPeerTestState::fromRow([
            DaemonManagerRtSyncPeerTestState::id => $stateId,
            DaemonManagerRtSyncPeerTestState::name => $name,
        ]));
    }

    /**
     * Puts one row into the collection cut into sets, as an agent of THIS node would have.
     *
     * @param string $stateId Row to write
     * @param string $ownerId Set the row is in
     * @param string $name Row label to write
     * @throws InvalidFormatException When the row is missing a field it is built from
     */
    public function writeSetRow(string $stateId, string $ownerId, string $name): void
    {
        $this->mountSetCollection()->add(DaemonManagerRtSyncPeerTestSetState::fromRow([
            DaemonManagerRtSyncPeerTestSetState::id => $stateId,
            DaemonManagerRtSyncPeerTestSetState::ownerId => $ownerId,
            DaemonManagerRtSyncPeerTestSetState::name => $name,
        ]));
    }

    /**
     * Reports a node joining the mesh, through the daemon's own membership hook.
     *
     * @param PeerNodeSession $session Exact reader receiving the snapshot
     */
    public function nodeJoined(string $nodeId): void
    {
        $this->onNodeJoined(ClusterNode::fromIdentity(
            NodeIdentity::of($nodeId, 'Node ' . $nodeId, NodeRole::Master, []),
            online: true,
            lastSeen: 0.0,
        ));
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new DaemonManagerRtSyncPeerTestAgentManagerDaemon();
    }

    /**
     * Records the port the announce step was handed and sends it on to the recording mesh.
     *
     * The real {@see PeerServer} is final and announces over live links, so the fake stands one
     * port lower: what the dispatch pass found is asserted from {@see $announcedThrough}, and
     * what it announced from the mesh. A pass that found nothing is passed on as nothing, or the
     * off-cluster case would be answered by the substitution rather than by the code.
     *
     * @param ?RtSyncMesh $mesh Peer server the dispatch pass found, or null off-cluster
     * @param SignalDTO $signal Signal being dispatched
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function broadcastRtSyncToPeers(?RtSyncMesh $mesh, SignalDTO $signal, ?SignalDispatch $origin = null): void
    {
        $this->announcedThrough[] = $mesh;

        parent::broadcastRtSyncToPeers($mesh === null ? null : $this->mesh, $signal, $origin);
    }

    /**
     * Answers which nodes are linked out of the stand-in mesh, for the drops of the copy to judge by.
     *
     * @param string $nodeId Node asked about
     * @return bool True when the stand-in mesh reports a link to it
     */
    protected function isNodeLinked(string $nodeId): bool
    {
        return in_array($nodeId, $this->mesh->linked, true);
    }

    /**
     * Redirects the snapshots this node hands over to the recording mesh, for the reason given
     * on {@see broadcastRtSyncToPeers()}.
     *
     * @param ?RtSyncMesh $mesh Peer server this node found, or null off-cluster
     * @param string $nodeId Node that joined
     * @param ?list<string> $onlyCollectionKeys The collections whose areas go, or null for every collection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function sendRtSnapshotsToNode(
        ?RtSyncMesh $mesh,
        PeerNodeSession $session,
        ?array $onlyCollectionKeys = null,
        ?SignalDispatch $origin = null,
    ): void {
        parent::sendRtSnapshotsToNode($mesh === null ? null : $this->mesh, $session, $onlyCollectionKeys, $origin);
    }

    /**
     * Redirects the request this node sends on a handshake to the recording mesh, for the reason
     * given on {@see broadcastRtSyncToPeers()}.
     *
     * @param ?RtSyncMesh $mesh Peer server this node found, or null off-cluster
     * @param PeerNodeSession $session Exact peer being asked
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @param ?list<RtHolderQuery> $deferred Original cues postponed on an earlier pass, or null for initial selection
     */
    protected function sendRtSnapshotQueryToNode(
        ?RtSyncMesh $mesh, PeerNodeSession $session, ?SignalDispatch $origin = null, ?array $deferred = null,
    ): void
    {
        parent::sendRtSnapshotQueryToNode($mesh === null ? null : $this->mesh, $session, $origin, $deferred);
    }

    /**
     * Redirects the question asked once a copy is confirmed for the first time to the recording mesh,
     * for the reason given on {@see broadcastRtSyncToPeers()}.
     *
     * @param ?RtSyncMesh $mesh Peer server this node found, or null off-cluster
     * @param list<string> $collections Collections just confirmed for the first time
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    protected function askHoldersOfConfirmedRtCopies(?RtSyncMesh $mesh, array $collections, ?SignalDispatch $origin = null): void
    {
        parent::askHoldersOfConfirmedRtCopies($mesh === null ? null : $this->mesh, $collections, $origin);
    }

    protected function serveRtInterest(
        ?RtSyncMesh $mesh, PeerNodeSession $session, array $collections, ?int $version, ?int $repairId, ?SignalDispatch $origin,
    ): void {
        parent::serveRtInterest($mesh === null ? null : $this->mesh, $session, $collections, $version, $repairId, $origin);
    }

    /**
     * Redirects the offers this node answers a request with to the recording mesh, for the reason
     * given on {@see broadcastRtSyncToPeers()}.
     *
     * @param ?RtSyncMesh $mesh Peer server this node found, or null off-cluster
     * @param PeerNodeSession $session Exact peer that asked
     * @param list<string> $collectionKeys RT collections it asked about
     * @return Generator<int, void> The prepared offer
     */
    protected function sendRtReplicaOffersToNode(?RtSyncMesh $mesh, PeerNodeSession $session, array $collectionKeys): Generator
    {
        return parent::sendRtReplicaOffersToNode($mesh === null ? null : $this->mesh, $session, $collectionKeys);
    }

    /**
     * Answers for membership from {@see $departedNodes}, for the reason given on
     * {@see broadcastRtSyncToPeers()}.
     *
     * The real answer comes from the cluster registry, and a unit has none: the peer server this
     * manager registers is real, but nothing behind it is, so left to itself the threshold could
     * only ever be seen in its silent direction.
     *
     * @param string $nodeId Node whose report arrived
     * @return bool True when this case declared the node departed
     */
    protected function nodeHasLeftTheMesh(string $nodeId): bool
    {
        return in_array($nodeId, $this->departedNodes, true);
    }

    /**
     * Mounts this node's runtime once, so a case can reach two collections of the same context.
     *
     * @return DaemonManagerRtSyncPeerTestRtContext Runtime of this node, with its collections
     */
    private function mountRuntime(): DaemonManagerRtSyncPeerTestRtContext
    {
        if (Hilos::$rt instanceof DaemonManagerRtSyncPeerTestRtContext) {
            return Hilos::$rt;
        }

        $context = new DaemonManagerRtSyncPeerTestRtContext();
        $context->configure();
        Hilos::$rt = $context;

        return $context;
    }
}

final class DaemonManagerRtSyncPeerTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type that was asked for
     * @param ?string $agentIndex Agent index that was asked for
     * @return AgentDaemonInterface Never returned; these cases start no agent
     * @throws AgentDaemonCreationFailedException Always
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('not used in test');
    }
}

/**
 * A signal payload that carries no collection at all, as a frame built against another
 * version of this transport could.
 */
final class DaemonManagerRtSyncPeerTestOpaqueSignalData implements SignalDataInterface
{
    /**
     * @return array<string, mixed> Nothing a sync step could read
     */
    public function toArray(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data Signal payload
     * @return static Restored payload
     */
    public static function fromArray(array $data): static
    {
        return new static();
    }
}

/**
 * A mesh that keeps what was announced to it instead of holding links to other nodes.
 */
final class DaemonManagerRtSyncPeerTestMesh implements RtClaimMesh, RtSyncMesh, SourceInterestMesh
{
    /** @var array<string, PeerNodeSession> Generations represented by the stand-in mesh */
    private array $sessions = [];

    public function __construct(private readonly DaemonManagerRtSyncPeerTestManager $manager)
    {
    }

    public function session(string $nodeId): PeerNodeSession
    {
        return $this->sessions[$nodeId] ??= new PeerNodeSession(
            $this->manager->peerServer, $nodeId, '0000000000000001', 'test-start', static fn () => null,
        );
    }


    /** @var list<string> Nodes this stand-in reports a live link to */
    public array $linked = [];

    /** @var list<list<PeerRtClaimEntry>> Claim reports announced to the whole mesh, in order */
    public array $announcedClaims = [];

    /**
     * @param list<PeerRtClaimEntry> $claims What each agent of the announcing node owns
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function announceRtClaims(array $claims, ?SignalDispatch $origin = null): void
    {
        $this->announcedClaims[] = $claims;
    }

    /**
     * Not exercised here: the verdict travels the leader's own send, which this stand-in never is.
     *
     * @param string $nodeId Node whose claim lost
     * @param list<RtClaimRefusal> $refusals Verdicts for that node
     */
    public function publishRtClaimRefusals(string $nodeId, array $refusals): void
    {
    }

    /** @var list<list<string>> Reader-interest lists announced to the mesh, in order */
    public array $interests = [];

    /** @var list<list<string>> Database reader-interest lists announced to the mesh, in order */
    public array $dbInterests = [];

    /** @var list<int> Numbers of the announcements made to the mesh, in order */
    public array $announcementNumbers = [];

    /** @var list<array{string, int, list<string>}> Answers to another node's announcements, in order */
    public array $interestAnswers = [];

    /** @var list<array{string, int, bool}> Repair dispositions */
    public array $repairAnswers = [];

    /** @var list<string|PeerSourceInterestAnsweredDTO> Accepted snapshots and full answers, in send order */
    public array $snapshotDelivery = [];

    public ?string $refusedSnapshotCollection = null;

    public function announceSourceInterest(SourceInterestPicture $picture, Closure $begin, Closure $complete): void
    {
        $version = count($this->announcementNumbers) + 2;
        $begin($version);
        $this->interests[] = $picture->rtCollections;
        $this->dbInterests[] = $picture->dbCollections;
        $this->announcementNumbers[] = $version;
        foreach ($this->linked as $nodeId) {
            $this->manager->addressSourceInterest($this->session($nodeId), $version, $picture->rtCollections, false);
        }
        $completion = $complete($version);
        if ($completion instanceof Generator) {
            foreach ($completion as $_) {
            }
        }
    }

    public function streamRtSnapshotToSession(
        PeerNodeSession $session, string $collectionKey, RtSnapshotScope $scope, bool $partialOwner, ?SignalDispatch $origin = null,
    ): PeerSendAdmission {
        if ($collectionKey === $this->refusedSnapshotCollection) {
            return PeerSendAdmission::Refused;
        }
        $this->streamRtSnapshotToNode($session->nodeId, $collectionKey, $scope, $partialOwner, $origin);
        $this->snapshotDelivery[] = $collectionKey;
        return PeerSendAdmission::Accepted;
    }

    public function sendSourceInterestAnswered(PeerNodeSession $session, int $version, array $refusedCollections): void
    {
        $this->interestAnswers[] = [$session->nodeId, $version, $refusedCollections];
        $this->snapshotDelivery[] = PeerSourceInterestAnsweredDTO::forVersion(DaemonManagerRtSyncPeerTest::LOCAL_NODE, $version, $refusedCollections);
    }

    public function sendRtRepairAnswered(PeerNodeSession $session, int $repairId, bool $refused): void
    {
        $this->repairAnswers[] = [$session->nodeId, $repairId, $refused];
        $this->snapshotDelivery[] = PeerSourceInterestAnsweredDTO::forRepair(DaemonManagerRtSyncPeerTest::LOCAL_NODE, $repairId, $refused);
    }

    /** @var list<DaemonManagerRtSyncPeerTestAnnouncement> Facts offered to the mesh, in order */
    public array $announcements = [];

    /** @var list<array{nodeId: string, collectionKey: string, rows: array<string, array<string, mixed>>}> Snapshots handed over, in order */
    public array $snapshots = [];

    /**
     * @param string $signalType RT sync signal type being announced
     * @param SignalDTO $signal RT sync signal the other nodes apply
     * @param bool $partialOwner Whether the announcing node holds only part of the right
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function broadcastRtSync(string $signalType, SignalDTO $signal, bool $partialOwner = false, ?SignalDispatch $origin = null): void
    {
        $this->announcements[] = new DaemonManagerRtSyncPeerTestAnnouncement($signalType, $signal, $partialOwner);
    }

    /**
     * @return list<PeerNodeSession> Sessions represented by this stand-in
     */
    public function rtSnapshotSessions(): array
    {
        return array_map($this->session(...), $this->linked);
    }

    /**
     * Takes the area the way the stream does - cut when it is taken - and keeps the rows the cut reads.
     *
     * @param string $nodeId Node being handed the area
     * @param string $collectionKey RT collection this node owns all or part of
     * @param RtSnapshotScope $scope The area this node owns
     * @param bool $partialOwner Whether this node holds only part of the right over the collection
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     */
    public function streamRtSnapshotToNode(
        string $nodeId,
        string $collectionKey,
        RtSnapshotScope $scope,
        bool $partialOwner,
        ?SignalDispatch $origin = null,
    ): void
    {
        $export = RtSnapshot::capture($collectionKey, $scope);
        $rows = [];
        while (!$export->isFinished()) {
            $portion = $export->advance(new RtWorkBudget());
            foreach ($portion?->ids ?? [] as $position => $stateId) {
                $rows[$stateId] = RtRowValues::nativeMap($portion->values[$position]);
            }
        }
        $this->snapshots[] = [
            'nodeId' => $nodeId,
            'collectionKey' => $collectionKey,
            'rows' => $rows,
            'scopeKeys' => $scope->rowKeys() ?? [],
            'scopeSetKeys' => $scope->setKeys() ?? [],
        ];
    }

    /** @var list<array{nodeId: string, collectionKeys: list<string>}> Requests addressed to one node, in order */
    public array $snapshotQueriesByNode = [];

    /** @var list<list<string>> Requests broadcast to the whole mesh, in order */
    public array $snapshotQueries = [];

    /**
     * @var list<array{nodeId: string, originNodeId: ?string, collectionKey: string,
     *     rows: array<string, array<string, mixed>>}> Offers sent, in order
     */
    public array $replicaOffers = [];

    /**
     * Stands in for the transport's own silence on an empty list, which is where that rule lives
     * ({@see PeerServer::sendRtSnapshotQueryToNode()}). The offer below has no such guard on
     * purpose: there, staying silent is the DAEMON's rule, so a case must be able to see it break.
     *
     * @param PeerNodeSession $session Exact peer being asked
     * @param list<string> $collectionKeys RT collections the asking node holds nothing of
     */
    public function sendRtSnapshotQueryToNode(PeerNodeSession $session, array $collectionKeys): void
    {
        if ($collectionKeys === []) {
            return;
        }

        $this->snapshotQueriesByNode[] = ['nodeId' => $session->nodeId, 'collectionKeys' => $collectionKeys];
    }

    /**
     * @param list<string> $collectionKeys RT collections the asking node holds nothing of
     */
    public function broadcastRtSnapshotQuery(array $collectionKeys): void
    {
        if ($collectionKeys === []) {
            return;
        }

        $this->snapshotQueries[] = $collectionKeys;
    }

    /**
     * @param PeerNodeSession $session Exact peer that asked for the collection
     * @param ?string $originNodeId Node that wrote these rows, or null when the sender wrote them
     * @param string $collectionKey RT collection the rows belong to
     * @param array<string, array<string, mixed>> $rows Rows by state id
     */
    public function sendRtReplicaOfferToNode(
        PeerNodeSession $session,
        ?string $originNodeId,
        string $collectionKey,
        array $rows,
    ): void {
        $this->replicaOffers[] = [
            'nodeId' => $session->nodeId,
            'originNodeId' => $originNodeId,
            'collectionKey' => $collectionKey,
            'rows' => $rows,
        ];
    }

    /**
     * @return DaemonManagerRtSyncPeerTestAnnouncement The one fact this node announced
     * @throws RuntimeException When it announced any other number of facts
     */
    public function singleAnnouncement(): DaemonManagerRtSyncPeerTestAnnouncement
    {
        if (count($this->announcements) !== 1) {
            throw new RuntimeException('One RT write announces exactly one fact.');
        }

        return $this->announcements[0];
    }
}

/**
 * One announcement as the mesh received it.
 */
final readonly class DaemonManagerRtSyncPeerTestAnnouncement
{
    /**
     * @param string $signalType RT sync signal type that was announced
     * @param SignalDTO $signal Signal that was announced
     * @param bool $partialOwner Whether the announcing node marked itself a partial owner
     */
    public function __construct(
        public string $signalType,
        public SignalDTO $signal,
        public bool $partialOwner = false,
    ) {
    }
}

/**
 * A worker server that records what the daemon wrote to its pool, instead of holding sockets.
 */
final class DaemonManagerRtSyncPeerTestWorkerServer extends WorkerServer
{
    public function __construct()
    {
    }

    /** This worker pool only records frames and hosts no singleton agents. */
    public function onLostSingletonHost(): void
    {
    }

    /**
     * @param int $index Worker slot
     * @return DaemonManagerRtSyncPeerTestWorkerClient Added transport
     */
    public function addWorker(int $index = DaemonManagerRtSyncPeerTestWorkerClient::WORKER_INDEX): DaemonManagerRtSyncPeerTestWorkerClient
    {
        $worker = new DaemonManagerRtSyncPeerTestWorkerClient($this);
        $worker->setWorkerIndex($index);
        $this->addClient($worker);
        $this->attachClient($worker);
        return $worker;
    }

    /**
     * @return DaemonManagerRtSyncPeerTestWorkerClient The one worker these cases fan out to
     */
    public function worker(): DaemonManagerRtSyncPeerTestWorkerClient
    {
        $worker = array_find($this->clients, static fn ($client): bool => $client instanceof DaemonManagerRtSyncPeerTestWorkerClient);
        DaemonManagerRtSyncPeerTest::assertInstanceOf(DaemonManagerRtSyncPeerTestWorkerClient::class, $worker);

        return $worker;
    }

    /**
     * @return list<string> Message type of each frame written to the pool, in order
     */
    public function frameTypes(): array
    {
        $types = [];
        foreach ($this->clients as $client) {
            if ($client instanceof DaemonManagerRtSyncPeerTestWorkerClient) {
                $types = [...$types, ...$client->frameTypes()];
            }
        }

        return $types;
    }

    /**
     * @return list<string> Collection named by each freshness frame written to the pool, in order
     */
    public function frozenCollections(): array
    {
        $collectionKeys = [];
        foreach ($this->clients as $client) {
            if ($client instanceof DaemonManagerRtSyncPeerTestWorkerClient) {
                $collectionKeys = [...$collectionKeys, ...$client->frozenCollections()];
            }
        }

        return $collectionKeys;
    }

    /**
     * Drops what has been written so far, so a case can assert on what one step wrote.
     *
     * The freezing cases need a replica in place before they cut the link, and putting it there
     * is itself a write to the pool - without this, every one of them would be asserting on the
     * frames of its own setup.
     */
    public function forgetFrames(): void
    {
        foreach ($this->clients as $client) {
            if ($client instanceof DaemonManagerRtSyncPeerTestWorkerClient) {
                $client->forgetFrames();
            }
        }
    }

    protected function onStart(): void
    {
    }
}

/**
 * A worker link that keeps what was written to it, so the fan-out can be read back.
 */
final class DaemonManagerRtSyncPeerTestWorkerClient extends WorkerClient
{
    /** @var int Index the daemon addresses this link by, and the key its reader interest is held under */
    public const int WORKER_INDEX = 1;

    /** @var string What {@see self::streamed()} names a snapshot by */
    public const string SNAPSHOT = 'snapshot';

    /** @var ?Closure(RtSyncStreamOperation): void Called once this end read each streamed operation */
    public ?Closure $onOperation = null;
    /** @var ?Closure(): void Fault of this worker's freeze visit, if any */
    public ?Closure $beforeFreeze = null;
    /** @var list<array<string, float>> Freshness metadata received with each snapshot */
    public array $snapshotStaleness = [];

    /** @var list<string> Raw frames the daemon wrote to this link, in order */
    private array $written = [];
    /** @var list<string> Message type of each frame, a streamed RT write read back as its operation's type */
    private array $types = [];
    /** Reads the RT stream the daemon writes to this link back into whole operations */
    private ?RtSyncStreamChannel $reader = null;
    /** @var list<?int> Interest reports the snapshots the daemon wrote to this link answer, as their heads name them */
    private array $snapshotAnnouncements = [];
    /**
     * @var list<array{string, string|list<string>}> What the RT stream to this link carried, in the order this end read
     *     it: an operation as its type and row, a snapshot as {@see self::SNAPSHOT} and the rows it carried
     */
    private array $streamed = [];

    /** @param WorkerServer $server Real coordinator for this socketless transport */
    public function __construct(WorkerServer $server)
    {
        new ReflectionProperty(WorkerClient::class, 'workerServer')->setValue($this, $server);
        $this->setWorkerIndex(self::WORKER_INDEX);
    }

    public function isRegistered(): bool
    {
        return true;
    }

    /**
     * @param WorkerRtStalenessMessageDTO $staleness Rows frozen or thawed
     * @param string $message Original packed frame
     * @param bool $replicaDeparture Whether this is an ordered departure mark
     * @param bool $preserveThaws Whether this mark follows existing confirming writes
     */
    public function sendRtStaleness(
        WorkerRtStalenessMessageDTO $staleness, string $message, bool $replicaDeparture = false, bool $preserveThaws = false,
    ): void
    {
        if ($staleness->since !== null) {
            $this->beforeFreeze?->__invoke();
        }
        parent::sendRtStaleness($staleness, $message, $replicaDeparture, $preserveThaws);
    }

    /**
     * @param string $data Frame the daemon wants written to this worker
     */
    public function send(string $data): void
    {
        $this->written[] = $data;
        $decoded = json_decode($data, true);
        $type = is_array($decoded) ? $decoded[WorkerDTO::TYPE] ?? null : null;
        if ($type === WorkerConstants::MESSAGE_RT_SYNC_STREAM) {
            $this->reader ??= new RtSyncStreamChannel(
                static function (): void {
                },
                function (RtSyncStreamOperation|RtSyncStreamSnapshot $operation, Closure $settled): ?Generator {
                    if ($operation instanceof RtSyncStreamSnapshot) {
                        $this->snapshotAnnouncements[] = $operation->announcement;

                        return (function () use ($operation, $settled): Generator {
                            $rowIds = [];
                            while (!$operation->isWhole() || $operation->hasRows()) {
                                $rows = $operation->takeRows();
                                if ($rows === null) {
                                    yield new RtWork();
                                } else {
                                    $rowIds = [...$rowIds, ...$rows->ids];
                                }
                            }
                            $this->snapshotStaleness[] = $operation->staleRows();
                            $this->streamed[] = [self::SNAPSHOT, $rowIds];
                            $settled(true);
                        })();
                    }
                    $this->types[] = $operation->signalType;
                    $this->streamed[] = [$operation->signalType, $operation->stateId];
                    $settled(true);
                    if ($this->onOperation !== null) {
                        ($this->onOperation)($operation);
                    }

                    return null;
                },
            );
            $this->reader->receive(WorkerRtSyncStreamDTO::fromArray($decoded)->frame);
        } elseif (is_string($type)) {
            $this->types[] = $type;
        }
    }

    /**
     * @return list<?int> Interest reports the snapshots written to this link answer, in order
     */
    public function snapshotAnnouncements(): array
    {
        return $this->snapshotAnnouncements;
    }

    /**
     * @return list<array{string, string|list<string>}> What the RT stream to this link carried, in the order this end
     *     read it ({@see self::$streamed})
     */
    public function streamed(): array
    {
        return $this->streamed;
    }

    /**
     * Drops what has been written to this link so far.
     */
    public function forgetFrames(): void
    {
        $this->written = [];
        $this->types = [];
        $this->streamed = [];
    }

    /**
     * @return list<string> Message type of each frame written to this link, in order; a streamed
     *     RT write counts once, as the type of the operation its parts carry
     */
    public function frameTypes(): array
    {
        return $this->types;
    }

    /**
     * @return list<array<string, mixed>> Freshness payloads written to this reader, in order
     */
    public function stalenessFrames(): array
    {
        $frames = [];
        foreach ($this->written as $frame) {
            $decoded = json_decode($frame, true);
            if (is_array($decoded) && ($decoded[WorkerDTO::TYPE] ?? null) === WorkerConstants::MESSAGE_RT_STALENESS) {
                $frames[] = $decoded;
            }
        }

        return $frames;
    }

    /**
     * The same frames read for WHAT froze rather than for what kind of frame it was: one freeze
     * now writes a frame per collection, and the type alone no longer tells them apart.
     *
     * @return list<string> Collection named by each freshness frame written here, in order
     */
    public function frozenCollections(): array
    {
        $collectionKeys = [];
        foreach ($this->written as $frame) {
            $decoded = json_decode($frame, true);
            if (!is_array($decoded) || ($decoded[WorkerDTO::TYPE] ?? null) !== WorkerConstants::MESSAGE_RT_STALENESS) {
                continue;
            }
            $collectionKey = $decoded[WorkerRtStalenessMessageDTO::FIELD_COLLECTION_KEY] ?? null;
            if (is_string($collectionKey)) {
                $collectionKeys[] = $collectionKey;
            }
        }

        return $collectionKeys;
    }
}

/**
 * Runtime context holding the one collection these cases replicate.
 */
final class DaemonManagerRtSyncPeerTestRtContext extends RtContext
{
    public const string ROWS = 'daemonManagerRtSyncPeerTestRows';

    public const string SET_ROWS = 'daemonManagerRtSyncPeerTestSetRows';

    /** The mounted collection, kept so a case can read it back without a lookup by key */
    public DaemonManagerRtSyncPeerTestStates $rows;

    /** The mounted collection cut into sets by its owner, kept for the same reason */
    public DaemonManagerRtSyncPeerTestSetStates $setRows;

    /** The framework store every master co-writes, mounted as a node carrying sessions has it */
    public HilosSessionRotations $rotations;

    /**
     * Registers the collections these cases replicate and the framework store beside them.
     */
    public function configure(): void
    {
        $this->rows = DaemonManagerRtSyncPeerTestStates::init();
        $this->_stateCollections[self::ROWS] = $this->rows;

        $this->setRows = DaemonManagerRtSyncPeerTestSetStates::init();
        $this->_stateCollections[self::SET_ROWS] = $this->setRows;

        $this->rotations = HilosSessionRotations::init();
        $this->_stateCollections[StateHilosSessionRotation::RT_COLLECTION] = $this->rotations;
    }
}

final class DaemonManagerRtSyncPeerTestStates extends RtStates
{
    public const string STATE_CLASS = DaemonManagerRtSyncPeerTestState::class;

    public int $presenceReads = 0;

    /**
     * @param ?string $id Queried source row
     * @return bool Whether the original collection holds it, counting presence queries
     */
    public function has(?string $id): bool
    {
        $this->presenceReads++;
        return parent::has($id);
    }
}

/**
 * The replicated row: an id and a label, which is all these cases read back.
 */
final class DaemonManagerRtSyncPeerTestState extends DaemonManagerRtSyncPeerTestCodecState
{
    public const string id = 'id';

    public const string name = 'name';

    private(set) string $id {
        get => $this->text(self::id);
        set {
            $this->setText(self::id, $value);
        }
    }

    public string $name {
        get => $this->text(self::name);
        set {
            $this->setText(self::name, $value);
        }
    }

    public int $serializations = 0;

    /**
     * @param array<string, mixed> $row Serialized runtime row
     * @return static Hydrated row
     * @throws InvalidFormatException When the row is missing a field it is built from
     */
    public static function fromRow(array $row): static
    {
        $instance = new static();
        $instance->id = self::requireString($row, self::id);
        $instance->name = self::requireString($row, self::name);
        $instance->markRtSyncBaseline();

        return $instance;
    }

    /** @param array<string, mixed> $diff Changed fields from the remote owner */
    public function applyDiff(array $diff): void
    {
        $this->name = self::patchString($diff, self::name, $this->name);
    }

    /**
     * @return string Row key
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed> Row payload
     */
    public function toArray(): array
    {
        $this->serializations++;
        return [
            self::id => $this->id,
            self::name => $this->name,
        ];
    }

    /** @return array<string, string> Text fields by key, with their defaults */
    protected static function textFields(): array
    {
        return [self::id => '', self::name => ''];
    }

    /** @return array<string, true> Fields a diff may change */
    protected static function patchFields(): array
    {
        return [self::name => true];
    }
}

final class DaemonManagerRtSyncPeerTestSetStates extends RtStates
{
    public const string STATE_CLASS = DaemonManagerRtSyncPeerTestSetState::class;
}

/**
 * A replicated row cut into sets by its owner: the set it is in is the value of that field.
 */
final class DaemonManagerRtSyncPeerTestSetState extends DaemonManagerRtSyncPeerTestCodecState
{
    public const string id = 'id';

    public const string ownerId = 'ownerId';

    public const string name = 'name';

    public const string SET_VIA = self::ownerId;

    private(set) string $id {
        get => $this->text(self::id);
        set {
            $this->setText(self::id, $value);
        }
    }

    private(set) string $ownerId {
        get => $this->text(self::ownerId);
        set {
            $this->setText(self::ownerId, $value);
        }
    }

    public string $name {
        get => $this->text(self::name);
        set {
            $this->setText(self::name, $value);
        }
    }

    public int $serializations = 0;

    /**
     * @param array<string, mixed> $row Serialized runtime row
     * @return static Hydrated row
     * @throws InvalidFormatException When the row is missing a field it is built from
     */
    public static function fromRow(array $row): static
    {
        $instance = new static();
        $instance->id = self::requireString($row, self::id);
        $instance->ownerId = self::requireString($row, self::ownerId);
        $instance->name = self::requireString($row, self::name);
        $instance->markRtSyncBaseline();

        return $instance;
    }

    /**
     * @return string Row key
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed> Row payload
     */
    public function toArray(): array
    {
        $this->serializations++;
        return [
            self::id => $this->id,
            self::ownerId => $this->ownerId,
            self::name => $this->name,
        ];
    }

    /** @return array<string, string> Text fields by key, with their defaults */
    protected static function textFields(): array
    {
        return [self::id => '', self::ownerId => '', self::name => ''];
    }

    /** @return array<string, true> Fields a diff may change */
    protected static function patchFields(): array
    {
        return [self::name => true];
    }
}

/**
 * A test row whose text fields live in its row values, as every production row's do, so a
 * snapshot streamed to this node can be staged into its collection.
 */
abstract class DaemonManagerRtSyncPeerTestCodecState extends RtState
{
    /** @return RtRowCodec Codec restoring this row class from its values */
    public function rowCodec(): RtRowCodec
    {
        return new DaemonManagerRtSyncPeerTestRowCodec(static::class);
    }

    /**
     * @param RtRowReader $in Values of a row
     * @return Generator<int, RtWork, int, static> The restored row
     * @throws InvalidFormatException When a field is missing or not text
     */
    public static function fromValues(RtRowReader $in): Generator
    {
        $prepared = yield from static::prepareValues($in, null);
        yield new RtWork();
        $instance = new static();
        $instance->replaceRowValues($prepared);

        return $instance;
    }

    /**
     * @param RtRowReader $diff Changed values
     * @return Generator<int, RtWork, int, void> The patch
     * @throws InvalidFormatException When a changed field is not text
     */
    public function patchValues(RtRowReader $diff): Generator
    {
        $prepared = yield from static::prepareValues($diff, $this->rowValues());
        yield new RtWork();
        $this->replaceRowValues($prepared);
    }

    /**
     * @param RtRowWriter $out Writer of the row's values
     * @return Generator<int, RtWork, int, void> The export
     */
    public function exportValues(RtRowWriter $out): Generator
    {
        return $this->frozenValues()->export($out);
    }

    /** @return array<string, string> Text fields by key, with their defaults */
    abstract protected static function textFields(): array;

    /** @return array<string, true> Fields a diff may change */
    abstract protected static function patchFields(): array;

    /** @return array<string, string> Defaults of the row's fields */
    protected function rowFieldDefaults(): array
    {
        return static::textFields();
    }

    /**
     * @param string $key Field to read
     * @return string Its value
     */
    protected function text(string $key): string
    {
        return isset($this->rowValues()[$key]) ? $this->rowValues()[$key]->toNative() : static::textFields()[$key];
    }

    /**
     * @param string $key Field to write
     * @param string $value Its value
     */
    protected function setText(string $key, string $value): void
    {
        $this->setRowValue($key, RtRowValues::fromNative($value));
    }

    /**
     * @param RtRowReader $input Values to read
     * @param ?array<string, mixed> $current The row's values a diff patches, null for a whole row
     * @return Generator<int, RtWork, int, array<string, mixed>> The prepared values
     * @throws InvalidFormatException When a field is missing or not text
     */
    private static function prepareValues(RtRowReader $input, ?array $current): Generator
    {
        $prepared = $current ?? [];
        foreach (array_keys(static::textFields()) as $key) {
            yield new RtWork();
            if ($current !== null && !isset(static::patchFields()[$key])) {
                continue;
            }
            $value = yield from $input->field($key);
            if ($value === null) {
                if ($current !== null) {
                    continue;
                }
                throw new InvalidFormatException('Runtime row is missing required key ' . $key);
            }
            $reader = $value->reader();
            if ($reader->kind() !== RtRowKind::Text) {
                throw new InvalidFormatException('Runtime row carries the wrong type under key ' . $key);
            }
            $prepared[$key] = yield from RtRowWriter::copy($reader, $input->arena(), RtRowRole::Candidate);
        }

        return $prepared;
    }
}

/** Codec of the test rows: their own values, restored by their class. */
final readonly class DaemonManagerRtSyncPeerTestRowCodec implements RtRowCodec
{
    /** @param class-string<DaemonManagerRtSyncPeerTestCodecState> $rowClass Row class restored */
    public function __construct(private string $rowClass)
    {
    }

    /**
     * @param RtState $state Row to export
     * @param RtRowWriter $out Writer of its values
     * @return Generator<int, RtWork, int, void> The export
     */
    public function export(RtState $state, RtRowWriter $out): Generator
    {
        if (!$state instanceof DaemonManagerRtSyncPeerTestCodecState) {
            throw new LogicException('The test codec exports its own rows only');
        }
        yield from $state->exportValues($out);
    }

    /**
     * @param RtRowReader $in Values of a row
     * @return Generator<int, RtWork, int, RtState> The restored row
     */
    public function restore(RtRowReader $in): Generator
    {
        return yield from ($this->rowClass)::fromValues($in);
    }

    /**
     * @param RtState $draft Row to patch
     * @param RtRowReader $diff Changed values
     * @return Generator<int, RtWork, int, void> The patch
     */
    public function patch(RtState $draft, RtRowReader $diff): Generator
    {
        if (!$draft instanceof DaemonManagerRtSyncPeerTestCodecState) {
            throw new LogicException('The test codec patches its own rows only');
        }
        yield from $draft->patchValues($diff);
    }
}

/** Placement mesh whose peers have answered every announced RT write. */
final class DaemonManagerRtSyncPeerTestPlacementMesh implements PlacementMesh
{
    /** @var list<array{string, PeerDTO}> Direct frames in send order */
    public array $sent = [];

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
        return [DaemonManagerRtSyncPeerTest::LOCAL_NODE, DaemonManagerRtSyncPeerTest::REMOTE_NODE];
    }

    public function afterRtWritesAnswered(Closure $then): void
    {
        $then();
    }
}

/** Placement executor stand-in: every agent fits and lands on worker 1. */
final class DaemonManagerRtSyncPeerTestPlacementExecutor implements PlacementExecutor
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
        return 1;
    }

    public function placedWorkerId(string $agentType, ?string $agentIndex): ?int
    {
        return 1;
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
