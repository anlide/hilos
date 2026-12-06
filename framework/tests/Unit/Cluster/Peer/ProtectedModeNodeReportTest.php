<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ConsensusInspection;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Leadership;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHandshakeSession;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\PendingLeadership;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\ProtectedMode\ProtectedModeQuiesceRoster;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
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
        new ReflectionMethod($server, 'onStart')->invoke($server);
        [$link, $far] = $this->link($server, 'node-b');
        $heartbeat = new PeerHeartbeatDTO(7, 'node-b', true);
        socket_write($far, $this->peerSession->lines($link, PeerTestMembership::snapshot(), $heartbeat, $this->leaderReport()));
        $link->read();
        $this->tick($server, 100.0);
        self::assertSame([false, true], array_column($this->rows(), 'quiesced'));

        socket_write($far, $this->peerSession->lines($link, PeerTestMembership::change(2, new MembershipLeaving('node-a')), $heartbeat));
        $link->read();
        self::assertSame('node-b', Hilos::$cluster->leadership()->leaderId());
        self::assertSame(7, Hilos::$cluster->leadership()->term());
        $this->tick($server, 101.0);
        self::assertSame([null, null], array_column($this->rows(), 'quiesced'));
        self::assertSame([false, false], array_column($this->rows(), 'isInitiator'));
        self::assertSame('verifying', $this->rows()[1]['phase']);
        $this->feed($link, $far, $this->leaderReport());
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
