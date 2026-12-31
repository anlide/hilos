<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeJsonReader;
use Hilos\Cluster\Peer\Topic\FreezeJsonReaderContainer;
use Hilos\Cluster\Peer\Topic\FreezeJsonScan;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\FreezeWireShape;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\PendingLeadership;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\ProtectedMode\ProtectedModeQuiesceRoster;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\JsonFrameCursor;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionGenerator;
use ReflectionMethod;
use ReflectionProperty;
use Socket;
use WeakReference;

/** Exercises the real typed peer path over socket pairs, without agents, DB or files. */
final class ProtectedModeNodeReportTest extends TestCase
{
    private PeerTestSession $peerSession;

    private ?EnvAccessor $previousEnv = null;
    private ?ClusterContext $previousCluster = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private array $previousVariables = [];
    private array $sockets = [];
    private ?string $leader = 'node-b';
    private int $term = 7;

    /** Mounts only the existing framework runtime and a read-only consensus test port. */
    protected function setUp(): void
    {
        $this->peerSession = new PeerTestSession();
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = null;
        foreach ([
            'SOCKET_READ_BUFFER_SIZE' => '65536',
            'CLUSTER_ENABLED' => 'true',
            'CLUSTER_NODE_ID' => 'node-a',
            'CLUSTER_NODE_NAME' => 'Local node',
            'CLUSTER_NODE_ROLE' => 'master',
            'CLUSTER_MASTER_SET' => 'node-a,node-b,node-c',
            'CLUSTER_LINK_KEEPALIVE_INTERVAL_MS' => '60000',
            'CLUSTER_LINK_TIMEOUT_MS' => '60000',
        ] as $key => $value) {
            $this->previousVariables[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        Hilos::$cluster = new ClusterContext();
        $leadership = $this->createMockForIntersectionOfInterfaces([Leadership::class, ConsensusInspection::class]);
        $leadership->method('leaderId')->willReturnCallback(fn(): ?string => $this->leader);
        $leadership->method('amLeader')->willReturnCallback(fn(): bool => $this->leader === 'node-a');
        $leadership->method('term')->willReturnCallback(fn(): int => $this->term);
        Hilos::$cluster->registerLeadership($leadership);
        Hilos::$rt = new NodeReportTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
    }

    /** Releases every socket and process-global test binding. */
    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousRouter;
        foreach ($this->previousVariables as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        parent::tearDown();
    }

    public function testNullableSnapshotRoundTripsWithoutAnIdentityOrPrivateData(): void
    {
        foreach ([
            new PeerProtectedModeNodeReportDTO(null, null, null, null, null),
            $this->leaderReport(),
        ] as $frame) {
            $parsed = PeerDTO::fromWire($frame->toJson());
            $this->assertInstanceOf(PeerProtectedModeNodeReportDTO::class, $parsed);
            $this->assertSame($frame->toArray(), $parsed->toArray());
            $this->assertSame(['type', 'phase', 'term', 'quiesceNodeIds', 'pendingNodeIds', 'initiatorNodeId'], array_keys($parsed->toArray()));
        }
    }

    public function testParserRequiresEveryNullableKey(): void
    {
        foreach (['phase', 'term', 'quiesceNodeIds', 'pendingNodeIds', 'initiatorNodeId'] as $field) {
            $data = $this->leaderReport()->toArray();
            unset($data[$field]);
            try {
                PeerProtectedModeNodeReportDTO::fromArray($data);
                $this->fail('Missing nullable key was accepted: ' . $field);
            } catch (PeerTransportException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testParserRejectsMalformedPhaseTermAndParticipantLists(): void
    {
        foreach ([
            ['phase' => 'invented'], ['phase' => 3], ['term' => '7'], ['term' => false],
            ['quiesceNodeIds' => ['x' => 'node-a']], ['quiesceNodeIds' => ['node-a', 'node-a']],
            ['quiesceNodeIds' => [null]], ['pendingNodeIds' => ['']], ['pendingNodeIds' => [7]],
            ['pendingNodeIds' => ['node-a', 'node-a']], ['pendingNodeIds' => ['other']],
            ['quiesceNodeIds' => null, 'pendingNodeIds' => []], ['initiatorNodeId' => 3],
        ] as $patch) {
            try {
                PeerProtectedModeNodeReportDTO::fromArray([...$this->leaderReport()->toArray(), ...$patch]);
                $this->fail('Malformed node report was accepted: ' . json_encode($patch));
            } catch (PeerTransportException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testInitialSelfAndTypedRemoteReportsPublishTheExistingRuntime(): void
    {
        $server = $this->server();
        $recorder = new NodeReportSyncRecorder();
        Hilos::$sr = $recorder;
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        $this->tick($server, 100.0);
        $this->assertSame([
            ['nodeId' => 'node-a', 'nodeName' => null, 'phase' => 'inactive', 'quiesced' => null,
                'isLeader' => false, 'isInitiator' => false, 'reportState' => 'current'],
        ], Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        $this->assertCount(1, $recorder->updates);
        $this->tick($server, 100.1);
        $this->assertCount(1, $recorder->updates);

        [$link, $far] = $this->link($server, 'node-b');
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 101.0);
        $this->assertSame([
            ['nodeId' => 'node-a', 'nodeName' => null, 'phase' => 'inactive', 'quiesced' => false,
                'isLeader' => false, 'isInitiator' => true, 'reportState' => 'current'],
            ['nodeId' => 'node-b', 'nodeName' => null, 'phase' => 'verifying', 'quiesced' => true,
                'isLeader' => true, 'isInitiator' => false, 'reportState' => 'current'],
        ], Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        $this->assertCount(2, $recorder->updates);
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 102.0);
        $this->assertCount(2, $recorder->updates);
    }

    public function testReplacementDiscardsOldReportAndReplacedCloseCannotEraseTheNewOne(): void
    {
        $server = $this->server();
        [$old, $oldFar] = $this->link($server, 'node-b');
        $this->feed($old, $oldFar, $this->leaderReport());
        $this->tick($server, 100.0);
        [$new, $newFar] = $this->link($server, 'node-b');
        $this->tick($server, 101.0);
        $this->assertSame([null, null], array_column($this->rows(), 'quiesced'));
        $this->assertSame('missing', $this->rows()[1]['reportState']);
        $this->feed($old, $oldFar, $this->leaderReport());
        $this->tick($server, 102.0);
        $this->assertNull($this->rows()[1]['phase']);

        // The new link parses at once; the replaced one parses nothing more.
        $this->feed($new, $newFar, new PeerProtectedModeNodeReportDTO('active', 7, ['node-b'], [], 'node-b'));
        $server->onLinkClosed($old);
        $server->removeClient($old);
        $this->tick($server, 103.0);
        $this->assertSame('active', $this->rows()[1]['phase']);
        $this->assertTrue($this->rows()[1]['quiesced']);
        $this->assertTrue($this->rows()[1]['isInitiator']);
        $server->onLinkClosed($new);
        $server->removeClient($new);
        $this->tick($server, 104.0);
        $this->assertSame('silent', $this->rows()[1]['reportState']);
        $this->assertNull($this->rows()[1]['phase']);
        $this->assertSame([null, null], array_column($this->rows(), 'quiesced'));
    }

    public function testTermAndLeadershipChangesCannotReviveCachedAcknowledgements(): void
    {
        $server = $this->server();
        [$link, $far] = $this->link($server, 'node-b');
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 100.0);
        $this->term = 8;
        $this->tick($server, 101.0);
        $this->assertSame([null, null], array_column($this->rows(), 'quiesced'));
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 102.0);
        $this->assertSame([false, false], array_column($this->rows(), 'isInitiator'));

        $fresh = new PeerProtectedModeNodeReportDTO('active', 8, ['node-a', 'node-b'], [], 'node-a');
        $this->feed($link, $far, $fresh);
        $this->tick($server, 103.0);
        $this->assertSame([true, true], array_column($this->rows(), 'quiesced'));
        $this->leader = null;
        $this->tick($server, 104.0);
        $this->assertSame([false, false], array_column($this->rows(), 'isLeader'));
        $this->assertSame([null, null], array_column($this->rows(), 'quiesced'));
        $this->leader = 'node-b';
        $this->tick($server, 105.0);
        $this->assertSame([null, null], array_column($this->rows(), 'quiesced'));
        $this->assertSame('active', $this->rows()[1]['phase']);
        $this->feed($link, $far, $fresh);
        $this->tick($server, 106.0);
        $this->assertSame([true, true], array_column($this->rows(), 'quiesced'));
    }

    public function testDepartureAndSameTermHeartbeatBetweenTicksRevokeOnlyTheRound(): void
    {
        $server = $this->server();
        PeerTestVoting::coordinator(
            new ClusterConsensusConfig('node-a', ['node-a', 'node-b'], 2, 1000, 1000, 100),
            $server, new NullLeadershipObserver(), savedTerm: 1,
        );
        new ReflectionMethod($server, 'onStart')->invoke($server);
        [$link, $far] = $this->link($server, 'node-b');
        $heartbeat = new PeerHeartbeatDTO(7, 'node-b', true);
        socket_write($far, $this->peerSession->lines($link, PeerTestMembership::snapshot(master: 'node-b'), $heartbeat, $this->leaderReport()));
        $link->read();
        $this->tick($server, 100.0);
        self::assertSame([false, true], array_column($this->rows(), 'quiesced'));

        socket_write($far, $this->peerSession->lines($link, PeerTestMembership::change(2, new MembershipLeaving('node-a')), $heartbeat));
        $link->read();
        self::assertNull(Hilos::$cluster->leadership()->leaderId());
        self::assertSame(7, Hilos::$cluster->leadership()->term());
        $this->tick($server, 101.0);
        self::assertSame([null, null], array_column($this->rows(), 'quiesced'));
        self::assertSame([false, false], array_column($this->rows(), 'isInitiator'));
        self::assertSame('verifying', $this->rows()[1]['phase']);
        [$resumed, $resumedFar] = $this->link($server, 'node-b');
        $this->feed($resumed, $resumedFar, $heartbeat);
        $this->feed($resumed, $resumedFar, $this->leaderReport());
        $this->tick($server, 102.0);
        self::assertSame([false, true], array_column($this->rows(), 'quiesced'));
    }

    #[TestWith([false], 'closing flag before disposal')]
    #[TestWith([true], 'exact client slot removed')]
    public function testAWorkingLinkCanBecomeIneligibleBeforeTheCloseCallback(bool $removeSlot): void
    {
        $server = $this->server();
        [$link, $far] = $this->link($server, 'node-b');
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 100.0);
        self::assertSame('current', $this->rows()[1]['reportState']);

        if ($removeSlot) {
            $server->removeClient($link);
        } else {
            $link->markShouldClose();
        }
        $this->tick($server, 101.0);
        self::assertSame('silent', $this->rows()[1]['reportState']);
        self::assertNull($this->rows()[1]['phase']);
        self::assertSame([null, null], array_column($this->rows(), 'quiesced'));
    }

    public function testLateNamesAndRestoredOrRemountedRuntimeUseTheLatestProjection(): void
    {
        $server = $this->server();
        Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('offline', 'Registry name', NodeRole::Slave, []), 0.0);
        $this->tick($server, 100.0);
        self::assertSame([null, null], array_column($this->rows(), 'nodeName'));
        Hilos::$rt->hilosClusterNodes->actions->publish('offline', 'alpha', 'slave', [], null, false, 0.0);
        $this->tick($server, 101.0);
        self::assertSame(['offline', 'node-a'], array_column($this->rows(), 'nodeId'));
        Hilos::$rt->hilosClusterNodes->actions->publish('offline', 'zulu', 'slave', [], null, false, 0.0);
        $this->tick($server, 102.0);
        $projected = $this->rows();
        self::assertSame([null, 'zulu'], array_column($projected, 'nodeName'));

        Hilos::$rt->hilosProtectedModeRuntime->actions->restoreFromDisk(ProtectedModeRuntime::create());
        self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        $this->tick($server, 103.0);
        self::assertSame($projected, $this->rows());

        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::create());
        self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        $this->tick($server, 104.0);
        self::assertSame($projected, $this->rows());

        Hilos::$rt->hilosProtectedModeRuntime->actions->updateMaintenanceNodes([]);
        self::assertSame([], $this->rows());
        $this->tick($server, 105.0);
        self::assertSame($projected, $this->rows());
    }

    public function testARefusedProjectionCanBeRetriedWithTheSameSourceFacts(): void
    {
        $server = $this->server();
        RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);
        try {
            $this->tick($server, 100.0);
            self::fail('The projection was written before its owner was ready');
        } catch (RtTruthSourceWriteNotAllowedException) {
            self::assertNull(Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
        } finally {
            RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        }
        $this->tick($server, 101.0);
        self::assertSame(['node-a'], array_column($this->rows(), 'nodeId'));
    }

    public function testSlaveOfflineNullAndMissingReportsStayInTheMembershipProjection(): void
    {
        $server = $this->server();
        Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('offline', 'Node offline', NodeRole::Slave, []), 0.0);
        [$slave, $slaveFar] = $this->link($server, 'slave', role: NodeRole::Slave);
        $this->link($server, 'missing');
        $this->feed($slave, $slaveFar, new PeerProtectedModeNodeReportDTO(null, null, null, null, null));
        $this->tick($server, 100.0);
        $this->assertSame(['missing', 'node-a', 'offline', 'slave'], array_column($this->rows(), 'nodeId'));
        $this->assertSame(['missing', 'current', 'silent', 'missing'], array_column($this->rows(), 'reportState'));
        $this->assertSame([null, 'inactive', null, null], array_column($this->rows(), 'phase'));
        $this->feed($slave, $slaveFar, new PeerProtectedModeNodeReportDTO('inactive', null, null, null, null));
        $this->tick($server, 101.0);
        $this->assertSame('current', $this->rows()[3]['reportState']);
    }

    public function testCandidatesAndRejectedForeignHandshakesCannotCreateRowsOrReports(): void
    {
        $server = $this->server();
        [$candidate] = $this->link($server, 'candidate', hello: false);
        $server->onProtectedModeNodeReportReceived($candidate, $this->leaderReport());
        $held = $this->heldCandidate($server, 'held');
        $server->onProtectedModeNodeReportReceived($held, $this->leaderReport());
        [$foreign, $far] = $this->link($server, 'foreign', certifiedName: 'another-authority');
        $server->onProtectedModeNodeReportReceived($foreign, $this->leaderReport());
        $this->tick($server, 100.0);
        $this->assertNull($foreign->remoteIdentity());
        // The held node is known from its earlier start; its candidate added no report to that row.
        $this->assertSame(['held', 'node-a'], array_column($this->rows(), 'nodeId'));
        $this->assertNull($this->rows()[0]['phase']);
        $this->assertSame('silent', $this->rows()[0]['reportState']);
    }

    public function testChangedReportsQuietTicksPeriodicRepairAndNewMasterLinks(): void
    {
        $server = $this->server();
        [$master, $masterFar] = $this->link($server, 'node-b');
        [$slave, $slaveFar] = $this->link($server, 'slave', role: NodeRole::Slave);
        $this->tick($server, 100.0);
        $first = $this->sentReports($master, $masterFar);
        $this->assertCount(1, $first);
        $this->assertSame('inactive', $first[0]->phase);
        $this->assertSame([], $this->sentReports($slave, $slaveFar));
        $this->tick($server, 101.0);
        $this->assertSame([], $this->sentReports($master, $masterFar));
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying();
        $this->tick($server, 102.0);
        $this->assertSame('verifying', $this->sentReports($master, $masterFar)[0]->phase);
        $this->tick($server, 106.9);
        $this->assertSame([], $this->sentReports($master, $masterFar));
        $this->tick($server, 107.0);
        $this->assertCount(1, $this->sentReports($master, $masterFar));
        [$newMaster, $newFar] = $this->link($server, 'new-master');
        $this->tick($server, 108.0);
        $this->assertCount(1, $this->sentReports($newMaster, $newFar));
        $this->assertCount(1, $this->sentReports($master, $masterFar));
    }

    public function testEquivalentIncomingReportsLeaveTheProjectionQuiet(): void
    {
        $server = $this->server();
        [$link, $far] = $this->link($server, 'node-b');
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 100.0);
        $reads = Hilos::$rt->clusterNodeReads;
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 101.0);
        self::assertSame($reads + 1, Hilos::$rt->clusterNodeReads);
        self::assertSame([false, true], array_column($this->rows(), 'quiesced'));
    }

    public function testLeaderSelfReportUsesTheCurrentRosterWithoutChangingTheFreeze(): void
    {
        $this->leader = 'node-a';
        $server = $this->server();
        $pending = ['node-b'];
        $revision = 0;
        $port = $this->createMockForIntersectionOfInterfaces([ProtectedModeCoordinator::class, ProtectedModeQuiesceRoster::class]);
        $port->method('quiesceRoster')->willReturn(FreezeBarrierRoster::fromNodes(['node-b']));
        $port->method('pendingNodesRevision')->willReturnCallback(static function () use (&$revision): int { return $revision; });
        $port->method('pendingNodeIds')->willReturnCallback(static function () use (&$pending): array { return $pending; });
        $server->registerProtectedMode($port);
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(
            new ProtectedModeQuiesceData('manual_maintenance', 'index', null, 'node-b', null), null,
        );
        [$link, $far] = $this->link($server, 'node-b');
        $this->tick($server, 100.0);
        $this->assertSame([true, false], array_column($this->rows(), 'quiesced'));
        $this->assertSame([false, true], array_column($this->rows(), 'isInitiator'));
        $this->assertSame(['node-b'], $this->sentReports($link, $far)[0]->pendingNodeIds);
        $pending = [];
        ++$revision;
        $this->tick($server, 101.0);
        $this->assertSame([true, true], array_column($this->rows(), 'quiesced'));
        $this->assertSame([], $this->sentReports($link, $far)[0]->pendingNodeIds);
        $pending = ['node-b'];
        ++$revision;
        $this->tick($server, 102.0);
        $this->assertSame([true, false], array_column($this->rows(), 'quiesced'));
    }

    public function testQuietLeaderTicksDoNotRematerializeTheParticipantList(): void
    {
        $this->leader = 'node-a';
        $server = $this->server();
        $participants = array_map(static fn (int $number): string => "node-{$number}", range(1, 70));
        $pending = array_slice($participants, 0, 40);
        $roster = FreezeBarrierRoster::fromNodes($participants);
        $original = WeakReference::create($roster);
        $port = $this->createMockForIntersectionOfInterfaces([ProtectedModeCoordinator::class, ProtectedModeQuiesceRoster::class]);
        $port->expects(self::never())->method('quiesceNodeIds');
        $port->method('quiesceRoster')->willReturnCallback(static function () use (&$roster): FreezeBarrierRoster {
            return $roster;
        });
        $port->expects(self::exactly(2))->method('pendingNodeIds')->willReturn($pending, []);
        $server->registerProtectedMode($port);
        [$link, $far] = $this->link($server, 'node-b');
        foreach ($participants as $nodeId) {
            Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of($nodeId, $nodeId, NodeRole::Slave, []), 0.0);
        }

        $loop = new EventLoop();
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $topic->bindDeliveryLoop($loop);
        try {
            $lastReport = new ReflectionProperty(PeerServer::class, 'lastProtectedModeNodeReport');
            $selection = new ReflectionProperty(PeerProtectedModeNodeReportDTO::class, 'participants');
            $this->tick($server, 100.0);
            $sent = $this->sentReports($link, $far)[0];
            self::assertSame($participants, $sent->quiesceNodeIds);
            self::assertSame($pending, $sent->pendingNodeIds);
            self::assertCount(72, $this->rows());
            $report = $lastReport->getValue($server);
            $wireList = $report->quiesceNodeIds;
            $reads = Hilos::$rt->clusterNodeReads;
            Hilos::$rt->hilosProtectedModeRuntime->actions->markProgress();
            self::assertNotNull(Hilos::$rt->hilosProtectedModeRuntime->progressAt);
            foreach ([101.0, 102.0, 103.0] as $now) {
                $this->tick($server, $now);
                self::assertSame(++$reads, Hilos::$rt->clusterNodeReads);
                self::assertSame($report, $lastReport->getValue($server));
                self::assertSame($roster, $selection->getValue($report));
                self::assertFalse($topic->hasDelivery());
                self::assertSame([], $this->sentReports($link, $far));
            }

            $roster = FreezeBarrierRoster::fromNodes(['node-b']);
            $this->tick($server, 104.0);
            self::assertSame(['node-b'], $this->sentReports($link, $far)[0]->quiesceNodeIds);
            self::assertNotNull($original->get());
            self::assertFalse($topic->hasDelivery());
            unset($report);
            self::assertNull($original->get());

            $retirement = new ReflectionProperty(FreezeTopic::class, 'retirements')->getValue($topic)->bottom();
            $seen = null;
            $loop->createReadyWork(static function () use (&$seen, $retirement): void {
                $seen = $retirement->key();
            })->markReady();
            $loop->tick();
            self::assertSame(32, $seen);
            $loop->tick();
            self::assertSame(64, $retirement->key());
            $loop->tick();
            self::assertFalse($retirement->valid());
            self::assertSame($participants, $wireList);
        } finally {
            $topic->retireDelivery();
            $loop->close();
        }
    }

    public function testTheNativeReportMovesOnePendingChangeThroughEveryMasterAndTheRtProjection(): void
    {
        $this->leader = 'node-a';
        $server = $this->server();
        $links = [$this->link($server, 'node-b'), $this->link($server, 'node-c')];
        foreach ($links as [$link, $far]) {
            self::assertSame([], $this->sentReports($link, $far));
        }
        $participants = $this->largeRoster();
        $pending = array_slice($participants, 0, 40);
        $revision = 0;
        $roster = FreezeBarrierRoster::fromNodes($participants);
        $port = $this->createMockForIntersectionOfInterfaces([ProtectedModeCoordinator::class, ProtectedModeQuiesceRoster::class]);
        $port->method('quiesceRoster')->willReturn($roster);
        $outstanding = FreezeBarrierRoster::fromNodes($pending);
        $port->method('pendingRoster')->willReturnCallback(static function () use (&$outstanding): ?FreezeBarrierRoster { return $outstanding; });
        $port->method('pendingNodesRevision')->willReturnCallback(static function () use (&$revision): int { return $revision; });
        $port->expects(self::never())->method('pendingNodeIds');
        $server->registerProtectedMode($port);
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerificationWindow(
            new ProtectedModeQuiesceData('manual_maintenance', 'index', null, 'node-b', null), null,
        );
        $loop = new EventLoop();
        $server->attachEventLoop($loop);
        try {
            $sent = $this->advanceLargeLocalReport($server, $loop, $links, 100.0);
            $localWire = new ReflectionProperty(PeerServer::class, 'nodeReportWire');
            $packedRoster = new ReflectionProperty($localWire->getValue($server), 'roster');
            $encodedRoster = $packedRoster->getValue($localWire->getValue($server));
            self::assertNotNull($encodedRoster);
            foreach ($sent as $report) {
                self::assertSame($participants, $report->quiesceNodeIds);
                self::assertSame($pending, $report->pendingNodeIds);
                self::assertGreaterThan(FreezeDispatchBudget::BYTES, strlen($report->toJson()));
            }
            self::assertCount(count($participants) + 3, $this->rows());
            $rows = array_column($this->rows(), 'quiesced', 'nodeId');
            $settled = array_pop($pending);
            self::assertFalse($rows[$settled]);
            $outstanding = FreezeBarrierRoster::fromNodes($pending);
            ++$revision;
            foreach ($this->advanceLargeLocalReport($server, $loop, $links, 101.0) as $report) {
                self::assertSame($participants, $report->quiesceNodeIds);
                self::assertSame($pending, $report->pendingNodeIds);
            }
            self::assertSame($encodedRoster, $packedRoster->getValue($localWire->getValue($server)));
            $updated = array_column($this->rows(), 'quiesced', 'nodeId');
            $rows[$settled] = true;
            self::assertSame($rows, $updated);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testNativeProjectionWaitsForCapacityAndRevokesTheOldMembershipAttempt(): void
    {
        $server = $this->server();
        $loop = new EventLoop();
        $shares = new FreezeDispatchBudget();
        $work = new WorkerCircleWork($shares);
        $work->bind($loop);
        $server->shareFreezeWorkBudget($shares);
        $server->shareFreezeRtWork($work);
        $server->attachEventLoop($loop);
        $room = false;
        RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
        RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool { return $room; });
        try {
            $row = Hilos::$rt->hilosProtectedModeRuntime;
            $row->actions->updateProgressEpoch('pending');
            $drain = function () use ($server, $loop): void {
                for ($turn = 0; $turn < 96; ++$turn) {
                    $loop->tick();
                    $this->tick($server, 100.0);
                }
            };
            $drain();
            $projection = new ReflectionProperty($server, 'nodeReportProjection');
            $original = $projection->getValue($server);
            self::assertTrue($original->isWaiting());
            self::assertFalse($loop->hasReadyWork());
            self::assertNull($row->maintenanceNodes);
            $drain();
            self::assertSame($original, $projection->getValue($server));
            self::assertFalse($loop->hasReadyWork());

            Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('new-node', 'Offline node', NodeRole::Slave, []), 100.0);
            $drain();
            self::assertFalse($original->isWaiting());
            self::assertTrue($projection->getValue($server)->isWaiting());
            self::assertFalse($loop->hasReadyWork());
            self::assertNull($row->maintenanceNodes);
            $room = true;
            RtOrdinaryAdmission::handOnCommitted();
            $drain();
            self::assertNull($projection->getValue($server));
            self::assertSame(['new-node', 'node-a'], array_column($this->rows(), 'nodeId'));
            $published = $row->maintenanceNodesBasis();
            $drain();
            self::assertSame($published, $row->maintenanceNodesBasis());
            self::assertFalse($loop->hasReadyWork());
        } finally {
            RtOrdinaryAdmission::reset();
            $server->detachEventLoop();
            $work->bind(null);
            $loop->close();
        }
    }

    /** @param bool $revoked Whether a later authority withdraws the original lift */
    #[TestWith([false], 'original release')]
    #[TestWith([true], 'revoked release')]
    public function testDirectLiftNoticeWaitsForCurrentReportsAndTheirRtPublication(bool $revoked): void
    {
        $server = $this->server();
        [$link, $far] = $this->link($server, 'node-b');
        $this->feed($link, $far, $this->leaderReport());
        $this->tick($server, 100.0);
        $loop = new EventLoop();
        $shares = new FreezeDispatchBudget();
        $work = new WorkerCircleWork($shares);
        $work->bind($loop);
        $server->shareFreezeWorkBudget($shares);
        $server->shareFreezeRtWork($work);
        $server->attachEventLoop($loop);
        $recorder = new NodeReportSyncRecorder();
        Hilos::$sr = $recorder;
        try {
            $drain = function () use ($server, $loop): void {
                for ($turn = 0; $turn < 96; ++$turn) {
                    $loop->tick();
                    $this->tick($server, 100.0);
                }
            };
            $drain();
            $notices = [];
            $defer = new ReflectionMethod($server, 'deferDirectLift');
            $defer->invoke($server, static fn (): bool => true, function (Closure $isCurrent) use (&$notices, $recorder): Closure {
                return function () use (&$notices, $recorder, $isCurrent): void {
                    self::assertTrue($isCurrent());
                    $notices[] = [array_column($this->rows(), 'phase'), array_column($this->rows(), 'quiesced'), count($recorder->updates)];
                };
            });
            $drain();
            self::assertSame(['inactive', 'verifying'], array_column($this->rows(), 'phase'));
            self::assertSame([], $notices);
            self::assertFalse($loop->hasReadyWork());

            $room = false;
            RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
            RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool { return $room; });
            Hilos::$rt->hilosProtectedModeRuntime->actions->updateProgressEpoch('pending');
            $updatesBeforeProjection = count($recorder->updates);
            $server->onProtectedModeNodeReportReceived($link, new PeerProtectedModeNodeReportDTO('inactive', $this->term, null, null, null));
            $drain();
            self::assertSame(['inactive', 'verifying'], array_column($this->rows(), 'phase'));
            self::assertSame([], $notices);
            self::assertFalse($loop->hasReadyWork());

            if ($revoked) {
                ++$this->term;
                $server->protectedModeReportEpoch();
            }
            $room = true;
            RtOrdinaryAdmission::handOnCommitted();
            $drain();
            self::assertSame(['inactive', 'inactive'], array_column($this->rows(), 'phase'));
            self::assertSame($revoked ? [] : [[['inactive', 'inactive'], [null, null], $updatesBeforeProjection + 1]], $notices);
            self::assertFalse($loop->hasReadyWork());
        } finally {
            RtOrdinaryAdmission::reset();
            $server->detachEventLoop();
            $work->bind(null);
            $loop->close();
        }
    }

    public function testAReplacedReportReaderPaysForReleaseAndTheSuccessorPublishesTheCompleteRound(): void
    {
        $server = $this->server();
        [$old, $far] = $this->link($server, 'node-b');
        $topic = new ReflectionProperty(PeerServer::class, 'freezeTopic')->getValue($server);
        $inbox = new ReflectionProperty(PeerServer::class, 'protectedModeNodeReports');
        $reader = new ReflectionProperty(PeerLink::class, 'nodeReportRead');
        $participants = $this->largeRoster();
        $pending = array_slice($participants, 0, 40);
        $frame = new PeerProtectedModeNodeReportDTO('verifying', $this->term, $participants, $pending, 'node-b');
        $loop = new EventLoop();
        $server->attachEventLoop($loop);
        try {
            $this->feed($old, $far, $frame);
            for ($turn = 0; $turn < 16 && $reader->getValue($old) === null; ++$turn) {
                $loop->tick();
                $old->read();
            }
            self::assertNotNull($reader->getValue($old));
            self::assertSame([], $inbox->getValue($server));
            [$new, $newFar] = $this->link($server, 'node-b');
            self::assertNull($reader->getValue($old));
            self::assertSame([], $inbox->getValue($server));
            $server->onLinkClosed($old);
            $server->removeClient($old);
            self::assertTrue($topic->hasDelivery());
            $retiredBytes = 0;
            for ($turn = 0; $turn < 256 && $topic->hasDelivery(); ++$turn) {
                $loop->tick();
                $budget = $server->freezeTransportBudget();
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                $retiredBytes += $budget->usedBytes();
            }
            self::assertFalse($topic->hasDelivery());
            self::assertGreaterThan(FreezeDispatchBudget::BYTES, $retiredBytes);

            array_pop($pending);
            $newFrame = new PeerProtectedModeNodeReportDTO('active', $this->term, $participants, $pending, 'node-b');
            $this->feed($new, $newFar, $newFrame);
            $receivedBytes = 0;
            for ($turn = 0; $turn < 4096 && $inbox->getValue($server) === []; ++$turn) {
                $loop->tick();
                $new->read();
                $budget = $server->freezeTransportBudget();
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
                $receivedBytes += $budget->usedBytes();
            }
            self::assertGreaterThan(FreezeDispatchBudget::BYTES, $receivedBytes);
            $report = $inbox->getValue($server)['node-b'];
            self::assertSame($newFrame->toArray(), $report->toArray());
            for ($turn = 0; $turn < 8192 && Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodesBasis()[1] === null; ++$turn) {
                $loop->tick();
                $this->tick($server, 100.0);
            }
            $projected = array_column($this->rows(), 'quiesced', 'nodeId');
            self::assertFalse($projected[$participants[0]]);
            self::assertTrue($projected[$participants[count($pending)]]);

            $epoch = new ReflectionProperty(PeerLink::class, 'nodeReportReadEpoch');
            $line = $frame->toJson() . "\n";
            $prefixBytes = 1024;
            $loop->tick();
            self::assertSame($prefixBytes, socket_write($newFar, substr($line, 0, $prefixBytes)));
            $new->read();
            self::assertNotNull($epoch->getValue($new));
            self::assertNull($reader->getValue($new));
            $this->leader = null;
            $server->protectedModeReportEpoch();
            $this->leader = 'node-b';
            $server->protectedModeReportEpoch();
            self::assertSame(strlen($line) - $prefixBytes, socket_write($newFar, substr($line, $prefixBytes)));
            for ($turn = 0; $turn < 128 && $epoch->getValue($new) !== null; ++$turn) {
                $loop->tick();
                $new->read();
            }
            self::assertNull($epoch->getValue($new));
            $kept = $inbox->getValue($server)['node-b'];
            self::assertSame('active', $kept->phase);
            self::assertNull($kept->pendingNodeIds);
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    /** @param bool $delimiterOnly Whether continuation starts at the completed report's LF */
    #[TestWith([false], 'continuation inside the report')]
    #[TestWith([true], 'continuation at the LF')]
    public function testMixedReadKeepsTheScannedReportPrefixInItsOriginalBuffer(bool $delimiterOnly): void
    {
        $server = $this->server();
        [$link, $far] = $this->link($server, 'node-b');
        $buffer = new ReflectionProperty(AbstractClient::class, 'readBuffer');
        $cursor = new ReflectionProperty(PeerLink::class, 'inputCursor')->getValue($link);
        $scan = new ReflectionProperty(JsonFrameCursor::class, 'scan');
        $inbox = new ReflectionProperty(PeerServer::class, 'protectedModeNodeReports');
        $report = new PeerProtectedModeNodeReportDTO('active', $this->term, $this->largeRoster(), [], 'node-b');
        $line = $report->toJson() . "\n";
        $prefixBytes = $delimiterOnly ? strlen($line) - 1 : FreezeDispatchBudget::BYTES + 1024;
        $ordinary = (new PeerPingDTO('mixed-read'))->toJson() . "\n";
        $first = $ordinary . substr($line, 0, $prefixBytes);
        $tail = substr($line, $prefixBytes);
        $loop = new EventLoop();
        $server->attachEventLoop($loop);
        try {
            self::assertSame(strlen($first), socket_write($far, $first));
            for ($dispatch = 0; $dispatch < 16 && $scan->getValue($cursor) < strlen($first); ++$dispatch) {
                $before = $scan->getValue($cursor);
                $loop->tick();
                $link->read();
                if ($before >= strlen($ordinary)) {
                    self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $scan->getValue($cursor) - $before);
                }
            }
            self::assertSame(strlen($first), $scan->getValue($cursor));
            self::assertSame(strlen($ordinary), $cursor->consumed);
            self::assertSame($first, $buffer->getValue($link));
            self::assertSame([], $inbox->getValue($server));

            self::assertSame(strlen($tail), socket_write($far, $tail));
            $loop->tick();
            $link->read();
            self::assertSame($tail, $buffer->getValue($link), 'No byte of the scanned prefix moves into the continuation buffer');
            $ranges = new ReflectionProperty(PeerLink::class, 'inputPrefixes')->getValue($link);
            self::assertSame([$first, strlen($ordinary), $prefixBytes], $ranges->bottom());
            unset($ranges);
            self::assertSame(strlen($tail) - 1, $scan->getValue($cursor));
            self::assertSame([], $inbox->getValue($server));
            $read = new ReflectionProperty(PeerLink::class, 'nodeReportRead')->getValue($link);
            $feed = array_find(new ReflectionGenerator($read)->getTrace(), static fn (array $frame): bool =>
                ($frame['class'] ?? null) === FreezeJsonReader::class && $frame['function'] === 'feed');
            self::assertSame(substr($line, 0, PeerFreezePartDTO::MAX_PART_BYTES), $feed['args'][0]);
            unset($read, $feed);

            for ($dispatch = 0; $dispatch < 256 && $inbox->getValue($server) === []; ++$dispatch) {
                $loop->tick();
                $link->read();
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $server->freezeTransportBudget()->usedBytes());
            }
            self::assertSame($report->toArray(), $inbox->getValue($server)['node-b']->toArray());
            self::assertSame('', $buffer->getValue($link));
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testOneGatherKeepsTheNativeReadsAroundAnOrdinaryLineAndAReport(): void
    {
        $server = $this->server();
        $loop = new EventLoop();
        $shared = new FreezeDispatchBudget();
        $server->shareFreezeWorkBudget($shared);
        $server->attachEventLoop($loop);
        try {
            [$link, $far] = $this->link($server, 'node-b');
            $transport = new ReflectionProperty(AbstractClient::class, 'transport')->getValue($link);
            $active = new ReflectionProperty(AbstractClient::class, 'readBuffer');
            $prefixes = new ReflectionProperty(PeerLink::class, 'inputPrefixes');
            $inbox = new ReflectionProperty(PeerServer::class, 'protectedModeNodeReports');
            $ordinary = (new PeerPingDTO('mixed-read'))->toJson() . "\n";
            $participants = $this->largeRoster();
            $participants[0] .= 'ė';
            $report = new PeerProtectedModeNodeReportDTO('active', $this->term, $participants, [], 'node-b');
            $line = $report->toJson() . "\n";
            $markerSplit = strpos($line, PeerProtectedModeNodeReportDTO::MESSAGE_TYPE) + 5;
            $stringSplit = strpos($line, 'ė') + 1;
            $first = substr($ordinary, 0, -1);
            $second = "\n" . substr($line, 0, $markerSplit);
            $third = substr($line, $markerSplit, $stringSplit - $markerSplit);
            $fourth = substr($line, $stringSplit);
            $transport->readLimits = [strlen($first), strlen($second), strlen($third), strlen($fourth)];

            self::assertSame(strlen($ordinary . $line), socket_write($far, $ordinary . $line));
            $link->read();
            self::assertSame([], $transport->readLimits, 'One client read gathered all four positive native reads');
            self::assertSame($fourth, $active->getValue($link));
            self::assertSame([[$second, 1, $markerSplit], [$third, 0, strlen($third)]], iterator_to_array($prefixes->getValue($link)));
            self::assertSame([], $inbox->getValue($server));

            $remaining = FreezeDispatchBudget::STEPS;
            $shared->workerDemand = static function () use (&$remaining): bool {
                return $remaining > 0;
            };
            $competing = $loop->createReadyWork(static function () use ($shared, $loop, &$remaining): void {
                if ($remaining > 0 && $shared->worker($loop)->takeExact(PeerFreezePartDTO::MAX_PART_BYTES) !== null) {
                    --$remaining;
                }
            });
            for ($dispatch = 0; $dispatch < 256 && $inbox->getValue($server) === []; ++$dispatch) {
                $competing->markReady();
                $loop->tick();
                $link->read();
                $peer = $shared->peer($loop);
                $worker = $shared->worker($loop);
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $peer->usedSteps() + $worker->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $peer->usedBytes() + $worker->usedBytes());
            }
            self::assertSame(0, $remaining);
            self::assertArrayHasKey('node-b', $inbox->getValue($server));
            self::assertSame($report->toArray(), $inbox->getValue($server)['node-b']->toArray());
        } finally {
            $server->detachEventLoop();
            $loop->close();
        }
    }

    public function testReportStringWaitsForExtractionUtf8AndAppendAtTheOriginalPosition(): void
    {
        $first = 'participant-';
        $text = 'é' . str_repeat('r', 64);
        $report = new PeerProtectedModeNodeReportDTO('active', $this->term, [$first . $text], [], 'node-b');
        $line = $report->toJson();
        $position = strpos($line, $text);
        $reader = new FreezeJsonReader(new FreezeJsonReaderContainer(FreezeWireShape::NodeReport, true, static function (Generator $release): void {
        }));
        $this->advanceReportCodec($reader->feed(substr($line, 0, $position)), new RtWorkBudget());
        $held = new ReflectionProperty(FreezeJsonReader::class, 'text');
        self::assertSame($first, $held->getValue($reader));

        $fragment = $reader->feed(substr($line, $position, strlen($text)));
        $width = strlen($text);
        $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, $width);
        $this->advanceReportCodec($fragment, $budget);
        self::assertSame($width, $budget->usedBytes());
        self::assertSame(1, $budget->usedSteps());
        self::assertSame($width, $fragment->current(), 'The unique scan was paid while extraction still waits');
        self::assertSame($first, $held->getValue($reader));

        foreach ([$width, 1, $width, $width] as $spent) {
            $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, $spent);
            $this->advanceReportCodec($fragment, $budget);
            self::assertSame($spent, $budget->usedBytes());
            self::assertSame(1, $budget->usedSteps());
            if ($fragment->valid()) {
                self::assertSame($first, $held->getValue($reader));
            }
        }
        self::assertFalse($fragment->valid());
        self::assertSame($first . $text, $held->getValue($reader));
        $this->advanceReportCodec($reader->feed(substr($line, $position + $width)), new RtWorkBudget());
        self::assertSame($report->toArray(), $reader->finish()->toArray());
    }

    /**
     * @param Generator<int, FreezeJsonScan|int, int> $read Decoder over one original fragment
     * @param RtWorkBudget $budget Allowance available before the next operation
     */
    private function advanceReportCodec(Generator $read, RtWorkBudget $budget): void
    {
        while ($read->valid()) {
            $step = $read->current();
            $granted = FreezeJsonScan::reserve($budget, $step);
            if ($granted === null) {
                return;
            }
            FreezeJsonScan::resume($read, $budget, $step, $granted);
        }
    }

    /** @return list<string> Valid report ids that make a diagnostic line exceed a whole dispatch */
    private function largeRoster(): array
    {
        return array_map(static fn (int $number): string => 'participant-' . $number . '-' . str_repeat('x', 90), range(1, 352));
    }

    /**
     * @param PeerServer $server Server preparing the original report
     * @param EventLoop $loop Shared dispatch through packing, sending and projection
     * @param list<array{PeerLink, Socket}> $recipients Real recipient sockets
     * @param float $now Fixed tick time for this version
     * @return list<PeerProtectedModeNodeReportDTO> Complete lines actually emitted by each writer
     */
    private function advanceLargeLocalReport(PeerServer $server, EventLoop $loop, array $recipients, float $now): array
    {
        $previousProjection = Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodesBasis()[1];
        $buffers = array_fill(0, count($recipients), '');
        $positioned = [];
        for ($turn = 0; $turn < 8192; ++$turn) {
            $loop->tick();
            $this->tick($server, $now);
            $emitted = 0;
            foreach ($recipients as $index => [$link, $far]) {
                $link->write();
                $piece = socket_read($far, 65536);
                if ($piece === false || $piece === '') {
                    continue;
                }
                $emitted += strlen($piece);
                $buffers[$index] .= $piece;
                if (str_ends_with($buffers[$index], "\n")) {
                    self::assertArrayNotHasKey($index, $positioned);
                    $frame = PeerDTO::fromWire(rtrim($buffers[$index], "\n"));
                    self::assertInstanceOf(PeerProtectedModeNodeReportDTO::class, $frame);
                    $positioned[$index] = $frame;
                }
            }
            $budget = $server->freezeTransportBudget();
            self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $budget->usedSteps());
            self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $budget->usedBytes());
            self::assertLessThanOrEqual($budget->usedBytes(), $emitted);
            $projection = Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodesBasis()[1];
            if (count($positioned) === count($recipients) && $projection !== $previousProjection) {
                return array_values($positioned);
            }
        }
        self::fail('The paid diagnostic report or its complete RT projection did not finish');
    }

    public function testSlaveSendsEvenWithoutRuntimeAndNeverPublishesAMasterProjection(): void
    {
        $server = $this->server(NodeRole::Slave);
        Hilos::$cluster->registerLeadership(new PendingLeadership());
        [$link, $far] = $this->link($server, 'node-b');
        Hilos::$rt = null;
        $this->tick($server, 100.0);
        $report = $this->sentReports($link, $far)[0];
        $this->assertNull($report->phase);
        $this->assertNull($report->term);
        $this->assertNull(Hilos::$rt);
        Hilos::$rt = new NodeReportTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        $this->tick($server, 101.0);
        $this->assertSame('inactive', $this->sentReports($link, $far)[0]->phase);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes);
    }

    /** @return PeerProtectedModeNodeReportDTO A follower-initiated direct window with one pending node */
    private function leaderReport(): PeerProtectedModeNodeReportDTO
    {
        return new PeerProtectedModeNodeReportDTO('verifying', 7, ['node-a', 'node-b'], ['node-a'], 'node-a');
    }

    /**
     * @param NodeRole $role Local role
     * @return PeerServer Real server without a listener or dial seeds
     */
    private function server(NodeRole $role = NodeRole::Master): PeerServer
    {
        return new PeerServer(
            '127.0.0.1',
            0,
            NodeIdentity::of('node-a', 'Node node-a', $role, []),
            [],
            PeerTestTls::unread(),
            PeerTestMarkers::shared(),
            ...PeerTestVoting::startupFor('node-a', $role),
        );
    }

    /**
     * @param PeerServer $server Owning server
     * @param string $nodeId Remote hello identity
     * @param NodeRole $role Remote role
     * @param bool $hello Whether the peer says hello, or the accepted link stays in its handshake
     * @param ?string $certifiedName Test transport's authenticated certificate identity
     * @return array{PeerLink, Socket} Link and remote socket
     */
    private function link(
        PeerServer $server,
        string $nodeId,
        NodeRole $role = NodeRole::Master,
        bool $hello = true,
        ?string $certifiedName = null,
    ): array {
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$near, $far] = $pair;
        socket_set_nonblock($near);
        socket_set_nonblock($far);
        $this->sockets = [...$this->sockets, $near, $far];
        $link = new PeerLink($near, $server, NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []), false,
            new NamedPeerTestTransport($near, $certifiedName ?? $nodeId));
        Closure::bind(static function () use ($server, $link): void {
            $server->addClient($link);
            $server->attachClient($link);
        }, null, PeerServer::class)();
        if (!$hello) {
            return [$link, $far];
        }
        $this->feed($link, $far, $this->hello($nodeId, $role, PeerTestStart::SAME, $this->peerSession->claimFor($server, $nodeId)));
        PeerTestSession::confirmResume($link, $far);
        if ($certifiedName === null) {
            $this->assertSame($nodeId, $link->remoteIdentity()?->nodeId);
        }
        return [$link, $far];
    }

    /**
     * A certified candidate that is not active yet: the peer comes back with a new start while the link of its
     * previous start still works, and the close of that link waits for a later cleanup turn, so the fresh session
     * holds its activation behind it.
     *
     * @param PeerServer $server Owning server
     * @param string $nodeId Remote hello identity
     * @return PeerLink Held candidate link
     */
    private function heldCandidate(PeerServer $server, string $nodeId): PeerLink
    {
        $this->link($server, $nodeId);
        $turn = PeerCleanup::STEPS_PER_TURN;
        $server->startPeerCleanup(static function () use (&$turn): bool {
            return --$turn > 0;
        });
        [$link, $far] = $this->link($server, $nodeId, hello: false);
        $this->feed($link, $far, $this->hello($nodeId, NodeRole::Master, PeerTestStart::RESTARTED, null));
        $this->assertSame($nodeId, $link->candidateIdentity()?->nodeId);
        $this->assertNull($link->remoteIdentity());
        return $link;
    }

    /**
     * @param string $nodeId Remote hello identity
     * @param NodeRole $role Remote role
     * @param string $start Remote master start
     * @param ?PeerHandshakeSession $session Session the hello claims
     * @return PeerHelloDTO Hello as the peer sends it
     */
    private function hello(string $nodeId, NodeRole $role, string $start, ?PeerHandshakeSession $session): PeerHelloDTO
    {
        return new PeerHelloDTO(
            PeerProtocol::VERSION,
            $nodeId,
            'Node ' . $nodeId,
            $role,
            [],
            PeerTestMarkers::onWire(),
            $start,
            PeerTestLimits::onWire(),
            PeerTestVoting::forRole($nodeId, $role),
            null,
            session: $session,
        );
    }

    /**
     * @param PeerLink $link Receiving link
     * @param Socket $far Remote socket
     * @param PeerDTO $frame Frame to parse and dispatch for real
     */
    private function feed(PeerLink $link, Socket $far, PeerDTO $frame): void
    {
        socket_write($far, $frame->toJson() . "\n");
        $link->read();
    }

    /**
     * @param PeerServer $server Real server whose post-consensus diagnostic pass is driven
     * @param float $now Deterministic tick time without sleeps
     */
    private function tick(PeerServer $server, float $now): void
    {
        Closure::bind(static function () use ($server, $now): void { $server->tickProtectedModeNodeReports($now); }, null, PeerServer::class)();
    }

    /**
     * @param PeerLink $link Sending link
     * @param Socket $far Remote socket
     * @return list<PeerProtectedModeNodeReportDTO> Diagnostic frames queued since the last observation
     */
    private function sentReports(PeerLink $link, Socket $far): array
    {
        $link->write();
        $bytes = socket_read($far, 131072);
        if ($bytes === false || $bytes === '') {
            return [];
        }
        $this->peerSession->record($link, $bytes);
        $reports = [];
        foreach (explode("\n", trim($bytes)) as $json) {
            $frame = PeerDTO::fromWire($json);
            if ($frame instanceof PeerProtectedModeNodeReportDTO) {
                $reports[] = $frame;
            }
        }
        return $reports;
    }

    /** @return list<array<string, string|bool|null>> Published local RT rows */
    private function rows(): array
    {
        $rows = Hilos::$rt->hilosProtectedModeRuntime->maintenanceNodes;
        $this->assertNotNull($rows);
        return $rows;
    }
}

final class NodeReportTestRtContext extends RtContext
{
    public int $clusterNodeReads = 0;

    /** No project state is needed beside the framework's mounted singleton. */
    public function configure(): void
    {
    }

    public function __get(string $name): RtCollection|RtItem|null
    {
        if ($name === HilosClusterNode::RT_COLLECTION) {
            ++$this->clusterNodeReads;
        }
        return parent::__get($name);
    }
}

final class NodeReportSyncRecorder extends SignalRouter
{
    /** @var list<RtSyncUpdatedSignalData> Updates sent to the existing local runtime transport */
    public array $updates = [];

    /**
     * @param string $signalName Existing runtime signal name
     * @param RtSyncSignalDataInterface $signalData Runtime update to observe
     */
    public function queueRtSyncSignal(string $signalName, RtSyncSignalDataInterface $signalData): void
    {
        if ($signalData instanceof RtSyncUpdatedSignalData) {
            $this->updates[] = $signalData;
        }
    }
}
