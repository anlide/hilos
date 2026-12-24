<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\MembershipPlacement;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMembership;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Unit tests for the cluster roster the master publishes into runtime state (HIL-337).
 *
 * The collection exists so a worker can learn that other nodes exist at all - the registry it
 * mirrors lives on the master and is reachable from nowhere else. What is pinned here is that
 * the mirror never disagrees with the registry: it is rebuilt from the snapshot on every
 * membership event, it keeps the row of a node that left instead of dropping it, and it says
 * the same thing on an install with no clustering at all, where it publishes the one node
 * there is. The last one is the case a reader would otherwise need a branch for, which is why
 * it is not left to the consumer.
 *
 * Publishing is also the one thing on the master loop that must never throw: an escaped
 * exception there ends the daemon, so a write the master is not the source for is written
 * down rather than raised.
 */
final class DaemonManagerClusterNodesTest extends TestCase
{
    private const string SELF = 'node-a';

    private const string PEER = 'node-b';

    private const string PEER_ADDRESS = '10.0.0.2:7000';

    private ?RtContext $previousRt = null;

    private ?SignalRouter $previousSignalRouter = null;

    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    protected function setUp(): void
    {
        $this->previousRt = Hilos::$rt;
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;

        putenv('CLUSTER_NODE_NAME=Standalone node');
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
        Hilos::$rt = new ClusterNodesTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(StateHilosClusterNode::RT_COLLECTION);
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        putenv('CLUSTER_ENABLED');
        putenv('CLUSTER_NODE_ID');
        putenv('CLUSTER_NODE_NAME');
        putenv('CLUSTER_NODE_ROLE');
        putenv('CLUSTER_NODE_CAPABILITIES');
        putenv('CLUSTER_PEER_ADVERTISE');

        parent::tearDown();
    }

    public function testWithoutClusteringTheMasterPublishesItselfAsTheOnlyRow(): void
    {
        $this->startMaster(new ClusterNodesTestManager());

        $this->assertCount(1, Hilos::$rt->hilosClusterNodes, 'A node with no cluster is one node, and it says so');

        $row = Hilos::$rt->hilosClusterNodes[StateHilosClusterNode::STANDALONE_NODE_ID];
        $this->assertNotNull($row, 'The standalone row is keyed by its effective id');
        $this->assertSame(StateHilosClusterNode::STANDALONE_NODE_ID, $row->nodeId);
        $this->assertSame('Standalone node', $row->name);
        $this->assertSame(NodeRole::Master->value, $row->role, 'A node on its own is its own master');
        $this->assertTrue($row->online, 'The node publishing the row is by definition up');
        $this->assertSame([], $row->capabilities);
        $this->assertNull($row->address, 'There is no mesh to advertise an address to');
        $this->assertSame('open', $row->placementMode, 'No leader is there to block a node on its own');
        $this->assertTrue($row->placementConfirmed);
    }

    public function testWithoutClusteringTheRowIsPublishedOnlyOnce(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->startMaster($manager);
        $published = Hilos::$rt->hilosClusterNodes[StateHilosClusterNode::STANDALONE_NODE_ID]?->lastSeen;
        $this->recordingRouter()->rtFrames = [];

        $this->publish($manager);

        $this->assertSame([], $this->recordingRouter()->rtFrames, 'Nothing happened, so nothing may go on the wire');
        $this->assertSame(
            $published,
            Hilos::$rt->hilosClusterNodes[StateHilosClusterNode::STANDALONE_NODE_ID]?->lastSeen,
            'Re-stamping the row on every call would make an unchanging node look like news',
        );
    }

    public function testConfiguredStandaloneIdKeysTheOnlyRow(): void
    {
        putenv('CLUSTER_NODE_ID=local-custom');
        $this->startMaster(new ClusterNodesTestManager());

        $this->assertCount(1, Hilos::$rt->hilosClusterNodes);
        $this->assertSame('local-custom', Hilos::$rt->hilosClusterNodes['local-custom']?->nodeId);
    }

    public function testWithoutAClusterContextTheMasterPublishesTheConfiguredName(): void
    {
        Hilos::$cluster = null;
        putenv('CLUSTER_NODE_NAME=Independent node');
        $this->startMaster(new ClusterNodesTestManager());

        $this->assertSame('Independent node', Hilos::$rt->hilosClusterNodes[StateHilosClusterNode::STANDALONE_NODE_ID]?->name);
    }

    public function testAJoinPublishesTheJoinedNodeWithEveryFieldOfItsRecord(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->enableCluster();
        $this->startMaster($manager);
        $peer = NodeIdentity::of(self::PEER, 'Node ' . self::PEER, NodeRole::Slave, ['gpu'], PeerAddress::fromString(self::PEER_ADDRESS));
        $offline = $this->recordOfflineNode('node-c', 'Learned offline');
        $manager->onNodeRecordChanged($offline);
        $this->assertNull(Hilos::$rt->hilosClusterNodes[$offline->nodeId]);
        $this->recordingRouter()->rtFrames = [];
        $seenAt = microtime(true);
        Hilos::$cluster?->registry()->merge($peer, true, $seenAt);

        $manager->onNodeJoined(ClusterNode::fromIdentity($peer, true, $seenAt));

        $row = Hilos::$rt->hilosClusterNodes[self::PEER];
        $this->assertNotNull($row, 'A node the registry knows is a node the workers may read');
        $this->assertSame('Node ' . self::PEER, $row->name);
        $this->assertSame(NodeRole::Slave->value, $row->role);
        $this->assertSame(['gpu'], $row->capabilities);
        $this->assertSame(self::PEER_ADDRESS, $row->address);
        $this->assertTrue($row->online);
        $this->assertSame($seenAt, $row->lastSeen);
        $this->assertSame('open', $row->placementMode);
        $this->assertFalse($row->placementConfirmed, 'The node has not stated its mode yet');
        $this->assertFalse(Hilos::$rt->hilosClusterNodes[$offline->nodeId]?->online);
        $this->assertSame([], $this->recordingRouter()->rtFrames, 'Neither new row should cause an update to an existing row');
    }

    /** A block set on a node that stays online is no join, and its row has to learn of it all the same. */
    public function testAPlacementModeStatedOnALiveSessionReachesTheRow(): void
    {
        $manager = new ClusterNodesTestManager();
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        $network = new ScriptedPeerNetwork();
        $rt = Hilos::$rt;

        try {
            $network->addNode(self::SELF, router: $this->recordingRouter());
            $network->addNode(self::PEER);
            $network->link(self::PEER, self::SELF);
            $network->run();
            $network->within(self::SELF, function () use ($manager, $network, $rt): void {
                Hilos::$rt = $rt;
                $this->startMaster($manager);
                Hilos::$cluster->registerMembershipObserver($manager);
                $row = Hilos::$rt->hilosClusterNodes[self::PEER];
                $this->assertSame('open', $row?->placementMode);
                $this->assertTrue($row?->placementConfirmed);
                $this->recordingRouter()->rtFrames = [];

                $server = $network->server(self::SELF);
                $link = array_values($server->getClients())[0];
                $server->onTopicSnapshotReceived($link, PeerTestMembership::snapshot());
                $server->onTopicChangeReceived($link, PeerTestMembership::change(2, new MembershipPlacement(NodePlacementMode::Blocked, 1)));
                $this->assertSame('open', $row->placementMode, 'The row waits for the publication pass');
                $this->runMasterIteration($manager);

                $this->assertSame('blocked', $row->placementMode);
                $this->assertTrue($row->placementConfirmed);
                $this->assertTrue($row->online);
                $frames = $this->recordingRouter()->rtFrames;
                $this->assertCount(1, $frames);
                $this->assertInstanceOf(RtSyncUpdatedSignalData::class, $frames[0]);
                $this->assertSame(self::PEER, $frames[0]->stateId);
                $this->assertSame([
                    StateHilosClusterNode::lastSeen => $row->lastSeen,
                    StateHilosClusterNode::placementMode => 'blocked',
                ], $frames[0]->row);

                // The copy missed a version, and the lost change may have been the mode.
                $server->onTopicChangeReceived($link, PeerTestMembership::change(4, new MembershipPlacement(NodePlacementMode::Open, 2)));
                $this->runMasterIteration($manager);

                $this->assertSame('blocked', $row->placementMode);
                $this->assertFalse($row->placementConfirmed);
                $this->assertTrue($row->online);
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testThePlacementModeOfThisVeryNodeReachesItsRowAndIsAlwaysConfirmed(): void
    {
        $this->enableCluster();
        $manager = new ClusterNodesTestManager();
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Blocked, 4));

        try {
            $this->startMaster($manager);
            Hilos::$cluster->registerMembershipObserver($manager);
            $row = Hilos::$rt->hilosClusterNodes[self::SELF];
            $this->assertSame('blocked', $row?->placementMode, 'The node came up in the mode it was left with');
            $this->assertTrue($row?->placementConfirmed);

            Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Open, 5));
            $this->runMasterIteration($manager);

            $this->assertSame('open', $row->placementMode);
            $this->assertTrue($row->placementConfirmed);

            putenv('CLUSTER_NODE_CAPABILITIES=gpu');
            Hilos::$cluster->registerLocalPlacementMode(new NodePlacementModeState(NodePlacementMode::Blocked, 6));
            Hilos::$cluster->reload();
            $this->assertSame(['gpu'], $row->capabilities);
            $this->assertSame('blocked', $row->placementMode, 'A re-read configuration says nothing of the mode');
            $this->assertTrue($row->placementConfirmed);
        } finally {
            $loop->close();
        }
    }

    /** Offline rows share a publication pass up to the join in a mixed snapshot. */
    public function testMembershipSnapshotPublishesOfflineRowsTogetherAndAChangeRenamesTheSameRow(): void
    {
        $manager = new ClusterNodesTestManager();
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        $run = new ReflectionMethod(DaemonManager::class, 'runGuardedIteration');
        $network = new ScriptedPeerNetwork();
        $rt = Hilos::$rt;

        try {
            $network->addNode(self::SELF, router: $this->recordingRouter());
            $network->addNode(self::PEER);
            $network->link(self::PEER, self::SELF);
            $network->run();
            $network->within(self::SELF, function () use ($manager, $network, $run, $rt): void {
                Hilos::$rt = $rt;
                $this->startMaster($manager);
                Hilos::$cluster->registerMembershipObserver($manager);
                $this->recordingRouter()->rtFrames = [];

                $server = $network->server(self::SELF);
                $link = array_values($server->getClients())[0];
                $introduced = NodeIdentity::of('node-c', 'First offline node', NodeRole::Slave, []);
                $other = NodeIdentity::of('node-d', 'Second offline node', NodeRole::Slave, []);
                $server->onTopicSnapshotReceived($link, PeerTestMembership::snapshot([
                    PeerNodeEntry::fromIdentity($introduced),
                    PeerNodeEntry::fromIdentity($other),
                ]));

                $this->assertNull(Hilos::$rt->hilosClusterNodes[$introduced->nodeId]);
                $this->assertNull(Hilos::$rt->hilosClusterNodes[$other->nodeId]);
                $run->invoke($manager, microtime(true));

                $row = Hilos::$rt->hilosClusterNodes[$introduced->nodeId];
                $this->assertNotNull($row);
                $this->assertSame($introduced->name, $row->name);
                $this->assertFalse($row->online);
                $seenAt = Hilos::$cluster->registry()->node($introduced->nodeId)->lastSeen;
                $this->assertSame($seenAt, $row->lastSeen);
                $this->assertFalse(Hilos::$rt->hilosClusterNodes[$other->nodeId]?->online);

                $this->recordingRouter()->rtFrames = [];
                $renamed = NodeIdentity::of($introduced->nodeId, 'Renamed offline node', $introduced->role, $introduced->capabilities);
                $server->onTopicChangeReceived($link, PeerTestMembership::change(2, PeerNodeEntry::fromIdentity($renamed)));
                $run->invoke($manager, microtime(true));

                $this->assertSame($row, Hilos::$rt->hilosClusterNodes[$introduced->nodeId]);
                $this->assertSame($renamed->name, $row->name);
                $this->assertFalse($row->online);
                $this->assertSame($seenAt, $row->lastSeen);
                $this->assertCount(1, $this->recordingRouter()->rtFrames);
                $frame = $this->recordingRouter()->rtFrames[0];
                $this->assertInstanceOf(RtSyncUpdatedSignalData::class, $frame);
                $this->assertSame($introduced->nodeId, $frame->stateId);
                $this->assertSame([StateHilosClusterNode::name => $renamed->name], $frame->row);

                $peer = Hilos::$cluster->registry()->node(self::PEER);
                $this->assertNotNull($peer);
                $this->assertTrue($peer->online);
                $updatedPeer = NodeIdentity::of($peer->nodeId, 'Renamed live peer', $peer->role, $peer->capabilities, $peer->address);
                $beforeJoin = NodeIdentity::of('node-e', 'Offline before join', NodeRole::Slave, []);
                $afterJoin = NodeIdentity::of('node-f', 'Offline after join', NodeRole::Slave, []);
                $rowAtJoin = null;
                $manager->afterNodeJoined = function (ClusterNode $joined) use ($updatedPeer, $beforeJoin, $afterJoin, &$rowAtJoin): void {
                    $this->assertSame($updatedPeer->nodeId, $joined->nodeId);
                    $rowAtJoin = Hilos::$rt->hilosClusterNodes[$beforeJoin->nodeId];
                    $this->assertSame($beforeJoin->name, $rowAtJoin?->name);
                    $this->assertFalse($rowAtJoin?->online);
                    $this->assertSame($updatedPeer->name, Hilos::$rt->hilosClusterNodes[$joined->nodeId]?->name);
                    $this->assertTrue(Hilos::$rt->hilosClusterNodes[$joined->nodeId]?->online);
                    $this->assertNull(Hilos::$rt->hilosClusterNodes[$afterJoin->nodeId]);
                };

                $server->onTopicSnapshotReceived($link, new PeerTopicSnapshotDTO(
                    PeerTopicName::Membership,
                    3,
                    new MembershipPicture([
                        PeerNodeEntry::fromIdentity($beforeJoin),
                        PeerNodeEntry::fromIdentity($updatedPeer),
                        PeerNodeEntry::fromIdentity($afterJoin),
                    ], null, null, PeerTestMembership::open()),
                ));

                $this->assertNotNull($rowAtJoin, 'The live record update called the join hook');
                $this->assertSame($afterJoin->name, Hilos::$cluster->registry()->node($afterJoin->nodeId)?->name);
                $this->assertNull(Hilos::$rt->hilosClusterNodes[$afterJoin->nodeId]);
                $run->invoke($manager, microtime(true));

                $this->assertSame($afterJoin->name, Hilos::$rt->hilosClusterNodes[$afterJoin->nodeId]?->name);
                $this->assertFalse(Hilos::$rt->hilosClusterNodes[$afterJoin->nodeId]?->online);
                $this->assertSame($rowAtJoin, Hilos::$rt->hilosClusterNodes[$beforeJoin->nodeId]);
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testPublishingARenameUpdatesTheSameRowAndSyncsOnlyItsName(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->enableCluster();
        $this->startMaster($manager);
        $beforeRename = Hilos::$rt->hilosClusterNodes[self::SELF];
        $this->recordingRouter()->rtFrames = [];

        Hilos::$rt->hilosClusterNodes->actions->publish(
            self::SELF,
            'Renamed node',
            NodeRole::Master->value,
            [],
            '10.0.0.1:7000',
            true,
            $beforeRename->lastSeen,
            NodePlacementMode::Open->value,
            true,
        );

        $this->assertCount(1, Hilos::$rt->hilosClusterNodes);
        $this->assertSame($beforeRename, Hilos::$rt->hilosClusterNodes[self::SELF]);
        $this->assertSame('Renamed node', Hilos::$rt->hilosClusterNodes[self::SELF]?->name);
        $this->assertCount(1, $this->recordingRouter()->rtFrames);
        $frame = $this->recordingRouter()->rtFrames[0];
        $this->assertInstanceOf(RtSyncUpdatedSignalData::class, $frame);
        $this->assertSame(StateHilosClusterNode::RT_COLLECTION, $frame->collectionKey);
        $this->assertSame(self::SELF, $frame->stateId);
        $this->assertSame([StateHilosClusterNode::name => 'Renamed node'], $frame->row);
        $this->assertSame([StateHilosClusterNode::name => 'Local node'], $frame->previous);
    }

    public function testAPublicationWithoutAMembershipChangeQueuesNothing(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->enableCluster();
        $this->startMaster($manager);
        $this->recordingRouter()->rtFrames = [];

        $this->publish($manager);

        $this->assertSame(
            [],
            $this->recordingRouter()->rtFrames,
            'The membership version has not moved, so there is nothing to walk and nothing to send',
        );
    }

    public function testAJoinLeavesTheNodesThatDidNotMoveOffTheWire(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->enableCluster();
        $this->startMaster($manager);
        $peer = NodeIdentity::of(self::PEER, 'Node ' . self::PEER, NodeRole::Slave, [], null);
        $seenAt = microtime(true);
        Hilos::$cluster?->registry()->merge($peer, true, $seenAt);
        $this->recordingRouter()->rtFrames = [];

        $manager->onNodeJoined(ClusterNode::fromIdentity($peer, true, $seenAt));

        // The publication walks the whole snapshot, so this node is re-published along with the
        // one that joined - and has to cost nothing, or every node in the mesh would be framed
        // again on each membership event. That is what makes the row's own diff, rather than the
        // caller's word for what changed, the only workable form here.
        $framedNodes = array_map(static fn(RtSyncSignalDataInterface $frame): string => $frame->stateId, $this->recordingRouter()->rtFrames);
        $this->assertNotContains(self::SELF, $framedNodes, 'A row nobody touched has no news in it');
    }

    public function testANodeThatLeftKeepsItsRowAndTurnsOffline(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->enableCluster();
        $this->startMaster($manager);
        $peer = NodeIdentity::of(self::PEER, 'Node ' . self::PEER, NodeRole::Slave, [], null);
        Hilos::$cluster?->registry()->merge($peer, true, microtime(true));
        $manager->onNodeJoined(ClusterNode::fromIdentity($peer, true, microtime(true)));
        $joinedAt = Hilos::$rt->hilosClusterNodes[self::PEER]?->lastSeen;
        $offline = $this->recordOfflineNode('node-c', 'Learned offline');
        $manager->onNodeRecordChanged($offline);
        $this->assertNull(Hilos::$rt->hilosClusterNodes[$offline->nodeId]);
        $this->recordingRouter()->rtFrames = [];
        $leftAt = microtime(true);
        Hilos::$cluster?->registry()->markOffline(self::PEER, $leftAt);

        $manager->onNodeLeft(ClusterNode::fromIdentity($peer, false, $leftAt));

        $row = Hilos::$rt->hilosClusterNodes[self::PEER];
        $this->assertNotNull($row, 'A node that was here and fell over is data, not the absence of it');
        $this->assertFalse($row->online);
        $this->assertGreaterThan((float)$joinedAt, $row->lastSeen, 'The row carries when the node was last seen, not when it joined');
        $this->assertFalse(Hilos::$rt->hilosClusterNodes[$offline->nodeId]?->online);
        $framedNodes = array_map(static fn (RtSyncSignalDataInterface $frame): string => $frame->stateId, $this->recordingRouter()->rtFrames);
        $this->assertSame([self::PEER], $framedNodes);
    }

    public function testAReloadOfTheLocalRecordReachesTheRow(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->enableCluster();
        $this->startMaster($manager);
        // The daemon registers itself at start; the reload is only announced to whoever asked.
        Hilos::$cluster?->registerMembershipObserver($manager);
        putenv('CLUSTER_NODE_CAPABILITIES=gpu');

        Hilos::$cluster?->reload();

        $this->assertSame(
            ['gpu'],
            Hilos::$rt->hilosClusterNodes[self::SELF]?->capabilities,
            'A reload is the one membership change nobody is told about, so the mirror has to hear it here',
        );
    }

    public function testANameOnlyReloadReachesTheExistingRuntimeRow(): void
    {
        $manager = new ClusterNodesTestManager();
        $this->enableCluster();
        $this->startMaster($manager);
        Hilos::$cluster?->registerMembershipObserver($manager);
        $beforeRename = Hilos::$rt->hilosClusterNodes[self::SELF];
        putenv('CLUSTER_NODE_NAME=Renamed node');

        Hilos::$cluster?->reload();

        $this->assertCount(1, Hilos::$rt->hilosClusterNodes);
        $this->assertSame($beforeRename, Hilos::$rt->hilosClusterNodes[self::SELF]);
        $this->assertSame('Renamed node', Hilos::$rt->hilosClusterNodes[self::SELF]?->name);
    }

    public function testAPublicationWithoutTheWriteRightIsWrittenDownRatherThanThrown(): void
    {
        $manager = new ClusterNodesTestManager();
        // What a master looks like when the registration never happened or was revoked. The guard
        // refuses the write; the daemon loop must survive the refusal.
        RtTruthSourceRegistry::unregisterDaemon(StateHilosClusterNode::RT_COLLECTION);

        $this->publish($manager);

        $this->assertCount(0, Hilos::$rt->hilosClusterNodes, 'The refused write leaves nothing behind, and nothing escapes');
    }

    public function testTimedPassesFinishAPartialPublicationUsingTheLatestRegistry(): void
    {
        $this->enableCluster();
        $manager = new ClusterNodesTestManager();
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        $this->recordOfflineNode(self::PEER, 'First node');
        $this->recordOfflineNode('node-c', 'Second node');
        $this->recordOfflineNode('node-d', 'Third node');
        $this->startMaster($manager);
        $router = $this->recordingRouter();
        $router->rtFrames = [];
        $publishedVersion = new ReflectionProperty(DaemonManager::class, 'publishedClusterVersion');
        $oldVersion = $publishedVersion->getValue($manager);

        RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
        RtOrdinaryAdmission::consumeBy(static fn (): bool => false);
        try {
            $manager->onNodeRecordChanged($this->recordOfflineNode(self::PEER, 'First renamed'));
            $manager->onNodeRecordChanged($this->recordOfflineNode('node-c', 'Second renamed'));
            $manager->onNodeRecordChanged($this->recordOfflineNode('node-d', 'Third renamed'));
            $beforeRefusal = hrtime(true) / 1e9;
            $this->runMasterIteration($manager);
            $this->assertRetryDeadline($this->retryTimer($manager), $beforeRefusal, hrtime(true) / 1e9);
            $this->assertSame($oldVersion, $publishedVersion->getValue($manager));
            $this->assertSame('First renamed', Hilos::$rt->hilosClusterNodes[self::PEER]?->name);
            $this->assertSame('Second node', Hilos::$rt->hilosClusterNodes['node-c']?->name);
            $this->assertSame('Third node', Hilos::$rt->hilosClusterNodes['node-d']?->name);
            $this->assertCount(1, $router->rtFrames);

            RtOrdinaryAdmission::consumeBy(null);
            RtOrdinaryAdmission::handOnCommitted();
            RtOrdinaryAdmission::consumeBy(static fn (): bool => false);

            $this->retryTimer($manager)->armAt(hrtime(true) / 1e9);
            $beforeRefusal = hrtime(true) / 1e9;
            $this->runMasterIteration($manager);
            $this->assertRetryDeadline($this->retryTimer($manager), $beforeRefusal, hrtime(true) / 1e9);
            $this->assertSame($oldVersion, $publishedVersion->getValue($manager));
            $this->assertSame('Second renamed', Hilos::$rt->hilosClusterNodes['node-c']?->name);
            $this->assertSame('Third node', Hilos::$rt->hilosClusterNodes['node-d']?->name);
            $this->assertCount(2, $router->rtFrames);

            RtOrdinaryAdmission::consumeBy(null);
            RtOrdinaryAdmission::handOnCommitted();
            $this->recordOfflineNode('node-d', 'Latest name');
            $this->runMasterIteration($manager);
            $this->assertSame('Third node', Hilos::$rt->hilosClusterNodes['node-d']?->name);

            $this->retryTimer($manager)->armAt(hrtime(true) / 1e9);
            $this->runMasterIteration($manager);

            $this->assertSame('Latest name', Hilos::$rt->hilosClusterNodes['node-d']?->name);
            $this->assertSame(Hilos::$cluster->registry()->version(), $publishedVersion->getValue($manager));
            $this->assertCount(3, $router->rtFrames);
            foreach ([self::PEER => 'First renamed', 'node-c' => 'Second renamed', 'node-d' => 'Latest name'] as $nodeId => $name) {
                $frame = array_shift($router->rtFrames);
                $this->assertInstanceOf(RtSyncUpdatedSignalData::class, $frame);
                $this->assertSame($nodeId, $frame->stateId);
                $this->assertSame([StateHilosClusterNode::name => $name], $frame->row);
            }
            $this->assertSame([], new ReflectionProperty(EventLoop::class, 'timers')->getValue($loop));
        } finally {
            $loop->close();
            RtOrdinaryAdmission::reset();
        }
    }

    public function testEventsCanRepairTheRosterEarlyWithoutPostponingOrDuplicatingTheRetry(): void
    {
        $this->enableCluster();
        $manager = new ClusterNodesTestManager();
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        $this->startMaster($manager);

        try {
            RtTruthSourceRegistry::unregisterDaemon(StateHilosClusterNode::RT_COLLECTION);
            $manager->onNodeRecordChanged($this->recordOfflineNode(self::PEER, 'First name'));
            $this->runMasterIteration($manager);
            $timer = $this->retryTimer($manager);
            $deadline = $timer->getDeadline();
            $this->assertNotNull($deadline);

            RtTruthSourceRegistry::registerDaemon(StateHilosClusterNode::RT_COLLECTION);
            RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
            RtOrdinaryAdmission::consumeBy(static fn (): bool => false);
            $manager->onNodeRecordChanged($this->recordOfflineNode(self::PEER, 'Second name'));
            $manager->onNodeRecordChanged($this->recordOfflineNode('node-c', 'Another node'));
            $this->runMasterIteration($manager);
            $this->assertSame('Second name', Hilos::$rt->hilosClusterNodes[self::PEER]?->name);
            $this->assertNull(Hilos::$rt->hilosClusterNodes['node-c']);
            $this->assertSame($timer, $this->retryTimer($manager));
            $this->assertSame($deadline, $timer->getDeadline());
            $this->assertCount(1, new ReflectionProperty(EventLoop::class, 'timers')->getValue($loop));

            RtOrdinaryAdmission::consumeBy(null);
            RtOrdinaryAdmission::handOnCommitted();
            $manager->onNodeRecordChanged($this->recordOfflineNode(self::PEER, 'Current name'));
            $this->runMasterIteration($manager);

            $this->assertSame('Current name', Hilos::$rt->hilosClusterNodes[self::PEER]?->name);
            $this->assertSame('Another node', Hilos::$rt->hilosClusterNodes['node-c']?->name);
            $this->assertNull($timer->getDeadline());
            $this->assertSame([], new ReflectionProperty(EventLoop::class, 'timers')->getValue($loop));
            $this->assertFalse(new ReflectionProperty(DaemonManager::class, 'clusterNodesPublicationPending')->getValue($manager));
        } finally {
            $loop->close();
            RtOrdinaryAdmission::reset();
        }
    }

    public function testTheInitialWriteRefusalSurvivesBindingTheLoopAndShutdownRetiresTheCue(): void
    {
        $this->enableCluster();
        $manager = new ClusterNodesTestManager();
        $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
        RtOrdinaryAdmission::bindSourceQueue($queue);
        $slot = $queue->reserve(1);
        $loop = new EventLoop();

        try {
            $beforeRefusal = hrtime(true) / 1e9;
            $this->startMaster($manager);
            $afterRefusal = hrtime(true) / 1e9;
            $this->assertCount(0, Hilos::$rt->hilosClusterNodes);
            $queue->cancel($slot);
            $queue->advance(new RtWorkBudget());

            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
            new ReflectionMethod(DaemonManager::class, 'armClusterNodesPublicationRetry')->invoke($manager);
            $timer = $this->retryTimer($manager);
            $this->assertRetryDeadline($timer, $beforeRefusal, $afterRefusal);

            $timer->armAt(hrtime(true) / 1e9);
            $loop->tick();
            $this->assertCount(0, Hilos::$rt->hilosClusterNodes, 'Only the guarded pass may publish the roster');
            $this->runMasterIteration($manager);

            $this->assertSame('Local node', Hilos::$rt->hilosClusterNodes[self::SELF]?->name);
            $this->assertNull($timer->getDeadline());

            RtTruthSourceRegistry::unregisterDaemon(StateHilosClusterNode::RT_COLLECTION);
            $manager->onNodeRecordChanged($this->recordOfflineNode(self::PEER, 'Offline node'));
            $this->runMasterIteration($manager);
            $timer = $this->retryTimer($manager);
            $callback = new ReflectionProperty(EventLoopTimer::class, 'callback')->getValue($timer);

            new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($manager);
            $callback();

            $this->assertNull($timer->getDeadline());
            $this->assertSame([], new ReflectionProperty(EventLoop::class, 'timers')->getValue($loop));
            $this->assertFalse(new ReflectionProperty(DaemonManager::class, 'clusterNodesPublicationPending')->getValue($manager));
            $this->assertNull(Hilos::$rt->hilosClusterNodes[self::PEER]);
        } finally {
            $loop->close();
            RtOrdinaryAdmission::reset();
        }
    }

    private function recordOfflineNode(string $nodeId, string $name): ClusterNode
    {
        $registry = Hilos::$cluster->registry();
        $registry->mergeMembership(NodeIdentity::of($nodeId, $name, NodeRole::Slave, []), microtime(true));

        return $registry->node($nodeId);
    }

    private function runMasterIteration(DaemonManager $manager): void
    {
        new ReflectionMethod(DaemonManager::class, 'runGuardedIteration')->invoke($manager, microtime(true));
    }

    private function retryTimer(DaemonManager $manager): EventLoopTimer
    {
        $timer = new ReflectionProperty(DaemonManager::class, 'clusterNodesPublicationRetryTimer')->getValue($manager);
        $this->assertInstanceOf(EventLoopTimer::class, $timer);

        return $timer;
    }

    private function assertRetryDeadline(EventLoopTimer $timer, float $beforeRefusal, float $afterRefusal): void
    {
        $deadline = $timer->getDeadline();
        $this->assertNotNull($deadline);
        $this->assertGreaterThanOrEqual($beforeRefusal + 60, $deadline);
        $this->assertLessThanOrEqual($afterRefusal + 60, $deadline);
    }

    /**
     * Puts the environment of a node started as part of a cluster in place.
     */
    private function enableCluster(): void
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=' . self::SELF);
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=' . NodeRole::Master->value);
        putenv('CLUSTER_PEER_ADVERTISE=10.0.0.1:7000');
        Hilos::$cluster = new ClusterContext();
    }

    /**
     * Runs the start-time step: the master takes the write right and publishes what it sees.
     *
     * @param DaemonManager $manager Manager to start the roster on
     */
    private function startMaster(DaemonManager $manager): void
    {
        new ReflectionMethod(DaemonManager::class, 'registerClusterNodesTruthSource')->invoke($manager);
    }

    /**
     * @param DaemonManager $manager Manager to run one publication on
     */
    private function publish(DaemonManager $manager): void
    {
        new ReflectionMethod(DaemonManager::class, 'publishClusterNodes')->invoke($manager);
    }

    /**
     * @return ClusterNodesRecordingSignalRouter Router recording the runtime frames this node queued
     */
    private function recordingRouter(): ClusterNodesRecordingSignalRouter
    {
        /** @var ClusterNodesRecordingSignalRouter $router */
        $router = Hilos::$sr;

        return $router;
    }
}

/**
 * Signal router that remembers the runtime frames queued through it.
 */
final class ClusterNodesRecordingSignalRouter extends SignalRouter
{
    /** @var list<RtSyncSignalDataInterface> Runtime frames queued since the last time this was emptied */
    public array $rtFrames = [];

    /**
     * @param string $signalName Runtime sync signal name
     * @param RtSyncSignalDataInterface $signalData Frame payload
     */
    public function queueRtSyncSignal(string $signalName, RtSyncSignalDataInterface $signalData): void
    {
        $this->rtFrames[] = $signalData;

        parent::queueRtSyncSignal($signalName, $signalData);
    }
}

/**
 * Runtime context carrying the framework's own state and nothing of a project's.
 */
final class ClusterNodesTestRtContext extends RtContext
{
    public function configure(): void
    {
    }
}

/**
 * Daemon manager with the test factories and an observation point after join.
 */
final class ClusterNodesTestManager extends DaemonManager
{
    /** @var (Closure(ClusterNode): void)|null Observer after the base join returns */
    public ?Closure $afterNodeJoined = null;

    /**
     * Lets the test read the published rows at the point a project override sees them.
     *
     * @param ClusterNode $node Node reported by membership
     */
    public function onNodeJoined(ClusterNode $node): void
    {
        parent::onNodeJoined($node);
        ($this->afterNodeJoined)?->__invoke($node);
    }

    /**
     * The manager binds the router the whole process then uses, so the recording one has to come
     * from here rather than be planted beside it - {@see DaemonManager::__construct()} would
     * replace anything planted.
     *
     * @return SignalRouter Router recording the runtime frames this node queues
     */
    protected function createSignalRouter(): SignalRouter
    {
        return new ClusterNodesRecordingSignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new ClusterNodesTestAgentManagerDaemon();
    }
}

/**
 * Agent manager that is never asked for a daemon in these cases.
 */
final class ClusterNodesTestAgentManagerDaemon extends AgentManagerDaemon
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
