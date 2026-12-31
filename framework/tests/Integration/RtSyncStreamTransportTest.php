<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Daemon\AgentRestartDoor;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Placement\NodePlacementReading;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Core\Daemon\SignalDispatch;
use Closure;
use Error;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\Topic\PeerPlacementTopic;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\HostedAgentsChange;
use Hilos\Cluster\Peer\Topic\HostedAgentFailure;
use Hilos\Cluster\Peer\Topic\HostedAgentRemoval;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsChange;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\RtClaimRefusal;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionPlan;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\HostedAgentFact;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageAgentRestarts;
use Hilos\Core\Daemon\PageAgentRestartWaiter;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Daemon\RtReplicaCohort;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessSessionSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalNameInterface;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SignalTypeInterface;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbSyncClearedSignalData;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\DaemonSection\DTO\DaemonAgentRestartRequestSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotImport;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtSnapshotStatus;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWorkLane;
use Hilos\Runtime\Snapshot\RtWorkScheduler;
use Hilos\Runtime\State\Collection\RtStates;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\AbstractSocket;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DbReHydrateCompleteDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\SystemSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncClearedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSnapshotRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;
use Hilos\Tests\Unit\Cluster\Peer\NamedPeerTestTransport;
use Hilos\Tests\Unit\Cluster\Peer\PeerSourceInterestFrames;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMembership;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestStart;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestRtContext;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestSetState;
use Hilos\Tests\Unit\WorkerRtStalenessDeliveryTestManager;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Socket;
use Throwable;
use WeakReference;

require_once dirname(__DIR__) . '/Unit/DaemonManagerRtSyncPeerTest.php';
require_once dirname(__DIR__) . '/Unit/WorkerRtStalenessDeliveryTest.php';

/**
 * The ordinary RT stream over real socket pairs into a real master: the worker frames are parsed
 * by the worker factory on both ends and the master's own WorkerClient, router FIFO and dispatch
 * carry the operation on; the peer frames cross the peer factory into the real peer receive door
 * and the master's remote apply. The case moves every part and every pass, and asserts the
 * position after each move. Nothing here touches the database, so no rollback harness is opened.
 */
final class RtSyncStreamTransportTest extends TestCase
{
    private const string COLLECTION = 'streamRows';

    private const string DB_COLLECTION = 'streamDbRows';

    /** Agent on the worker whose link a case closes, the one owner of the collection on this node */
    private const string WRITER = 'stream_writer';

    private ?SignalRouter $previousRouter;
    private ?ClusterContext $previousCluster;
    private ?RtContext $previousRt;
    private ?HilosDbContext $previousDb;
    /** @var list<Socket> */
    private array $sockets = [];
    private RtSyncStreamTransportTestManager $master;
    private RtSyncStreamTransportTestWorker $reader;
    private WorkerClient $readerLink;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRt = Hilos::$rt;
        $this->previousDb = Hilos::$db;
        Hilos::$cluster = null;
        Hilos::$rt = null;
        RtOrdinaryAdmission::reset();
        $this->master = new RtSyncStreamTransportTestManager();
        [$this->reader, $this->readerLink] = $this->link(2);
        $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION], [], 1));
        $this->readerLink->read();
        // The answer is a snapshot of the collection in the link's stream; the reader takes it before the case.
        $this->master->drain();
        $this->deliverToReader();
        $this->assertSame(['snapshot ' . self::COLLECTION], $this->reader->applied);
        $this->reader->applied = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        RtOrdinaryAdmission::reset();
        // Process-wide, so the rows one case froze would otherwise be frozen for the next.
        RtStaleness::reset();
        Hilos::$sr = $this->previousRouter;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = $this->previousRt;
        Hilos::$db = $this->previousDb;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheCutAndTheLocalSnapshotBehindItUseTheirOriginalPositionsAcrossAFailedFreezeVisit(bool $started): void
    {
        [$here] = $this->peerLinks();
        $session = $here->nodeSession();
        $remote = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $local = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $original = ['id' => 'replica', 'name' => $started ? str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES) : 'original'];
        RtSnapshot::replace($remote, ['replica' => $original]);
        $agents = $this->master->getAgentManagerDaemon();
        $agents->rtReplicaOriginMap()->note($session->nodeId, $remote, ['replica']);
        $writer = new RtSyncStreamTransportTestAgent();
        $writer->setWorkerClient($this->readerLink);
        $agents->addAgent(self::WRITER, $writer, $this->readerLink->getWorkerIndex(), false);
        $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(self::WRITER, [self::COLLECTION, $local]));
        $confirmation = $agents->rtCopyConfirmation();
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $busy = true;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                while ($busy) {
                    yield;
                }
            });
            $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION, $remote], [], 2));
            $this->readerLink->read();
            $this->assertTrue($this->readerLink->rtSyncStream()->isWriting());
            $this->assertCount(1, $this->reader->snapshotRows);
            $confirmation->awaitPeers(true);
            $confirmation->announce([$remote, $local], [$remote], null);
            RtSnapshot::replace($remote, ['replica' => ['id' => 'replica', 'name' => 'later']]);
            if ($started) {
                $busy = false;
                $this->master->drain();
            }

            $this->readerLink->refuseFreeze = true;
            $session->session->end(PeerSessionEndReason::Left);
            $lossAt = $session->rtReplicaLossAt;
            $this->assertNotNull($lossAt);
            $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION, $remote, $local], [], 3));
            $this->reader->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'local-write', ['owner' => null]));
            $this->readerLink->read();
            $busy = false;
            $this->dispatchToReader(count($this->reader->received) + 2);

            $this->assertSame(RtSyncStreamStatus::Applied, end($this->reader->answers)->status);
            $this->assertSame([], $this->reader->staleness);
            $this->assertFalse($session->rtReplicasFrozen);
            $this->assertTrue($confirmation->isAwaited($remote));
            $this->assertFalse($confirmation->isAwaited($local));
            if ($started) {
                $this->assertCount(1, $this->reader->snapshotHeaders, 'The started X holds its continuation and Y has no earlier position');
                $this->readerLink->refuseFreeze = false;
                $this->fireReplicaFreezeRetry($loop);
                $this->dispatchToReader(count($this->reader->received) + 3);
                $this->assertSame([$lossAt], array_column($this->reader->staleness, 'since'));
                $this->assertTrue($session->rtReplicasFrozen);
            }
            $this->assertSame([['replica' => $original], []], array_slice($this->reader->snapshotRows, 1));
            $this->assertSame([
                [$remote, 2, 2, $started ? [] : ['replica' => $lossAt]],
                [$local, 3, 3, []],
            ], array_slice($this->reader->snapshotHeaders, 1));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    public function testCreditCannotAdvanceAnOriginalCutBeforeItsBudgetedFreezeVisit(): void
    {
        [$here] = $this->peerLinks();
        $session = $here->nodeSession();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $rows = ['replica' => ['id' => 'replica', 'name' => str_repeat('r', RtSyncStreamFrame::MAX_PART_BYTES)]];
        for ($id = 0; $id < RtWorkBudget::DEFAULT_STEPS * 3; ++$id) {
            $key = 'replica-' . $id;
            $rows[$key] = ['id' => $key, 'name' => 'quiet'];
        }
        RtSnapshot::replace($collection, $rows);
        $this->master->getAgentManagerDaemon()->rtReplicaOriginMap()->note($session->nodeId, $collection, array_keys($rows));
        $loop = new EventLoop();
        try {
            [$other, $otherLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $writer = new RtSyncStreamTransportTestAgent();
            $writer->setWorkerClient($this->readerLink);
            $agents->addAgent(self::WRITER, $writer, $this->readerLink->getWorkerIndex(), false);
            $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(self::WRITER, [self::COLLECTION]));
            foreach ([$this->readerLink, $otherLink] as $client) {
                $agents->handleSourceInterest(new WorkerSourceInterestDTO([self::COLLECTION, $collection], [], 2), $client->getWorkerIndex());
                $client->rtSyncStream()->sendSnapshot($collection, RtSnapshotScope::whole(), announcement: 2);
            }
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $this->master->drain();
            $this->assertTrue($this->readerLink->hasPendingWrite(), 'The original snapshot has a part ready for a worker credit');
            $session->session->end(PeerSessionEndReason::Left);
            $lossAt = $session->rtReplicaLossAt;
            $this->assertNotNull($lossAt);
            $this->assertFalse($session->rtReplicasFrozen);
            $this->deliverToReader();
            $this->assertCount(1, $this->reader->snapshotRows, 'Credit cannot expose a cut whose visit has not prepared its metadata');
            $this->reader->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'independent', ['owner' => null]));
            $this->readerLink->read();
            $work = new ReflectionProperty(DaemonManager::class, 'rtWork')->getValue($this->master);
            for ($pass = 0; $pass < 16 && $this->reader->answers === []; ++$pass) {
                $work->beginPass();
                $this->master->drain();
                $this->deliverToReader();
            }
            $this->assertNotEmpty($this->reader->answers, 'The independent incoming write receives its own answer');
            $this->assertSame(RtSyncStreamStatus::Applied, end($this->reader->answers)->status);
            $this->assertFalse($session->rtReplicasFrozen, 'Independent incoming work can answer before the last original visit');
            for ($pass = 0; $pass < RtWorkBudget::DEFAULT_STEPS * 16; ++$pass) {
                if ($session->rtReplicasFrozen && count($this->reader->snapshotRows) >= 2 && $other->snapshotRows !== []) {
                    break;
                }
                $work->beginPass();
                $this->master->drain();
                $this->deliverToReader();
                $otherLink->write();
                $other->read();
                $otherLink->read();
            }
            $this->assertTrue($session->rtReplicasFrozen);
            foreach ([$this->reader, $other] as $worker) {
                $received = [];
                foreach ($worker->staleness as $mark) {
                    foreach ($mark->stateIds as $stateId) {
                        $received[$stateId] = $mark->since;
                    }
                }
                $this->assertEquals(array_fill_keys(array_keys($rows), $lossAt), $received);
            }
            $this->assertEquals($rows, $this->reader->snapshotRows[1]);
            $this->assertSame([$collection, 2, 2, []], $this->reader->snapshotHeaders[1]);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([true, true, false])]
    #[TestWith([true, true, true])]
    #[TestWith([true, true, false, true])]
    #[TestWith([true, true, true, false, false])]
    public function testTheConfirmationAndItsThawCrossBeforeTheSecondReplicaLossMark(
        bool $sawFirst, bool $confirmAgain, bool $refuseSecondNotice, bool $lateReceipt = false,
        bool $confirmAfterRefusal = true,
    ): void
    {
        [$here, , , , $peer] = $this->peerLinks();
        $first = $here->nodeSession();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $original = ['id' => 'replica', 'name' => 'Ada'];
        RtSnapshot::replace($collection, ['replica' => $original, 'quiet' => ['id' => 'quiet', 'name' => 'Quiet']]);
        $this->master->getAgentManagerDaemon()->rtReplicaOriginMap()->note($first->nodeId, $collection, ['replica', 'quiet']);
        $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION, $collection], [], 2));
        $this->readerLink->read();
        $this->deliverToReader();
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $this->readerLink->refuseFreeze = !$sawFirst;
            $first->session->end(PeerSessionEndReason::Left);
            $t1 = $first->rtReplicaLossAt;
            $this->assertNotNull($t1);
            $this->deliverToReader();
            $this->assertSame($sawFirst ? [$t1] : [], array_column($this->reader->staleness, 'since'));
            $this->reader->replicaEvents = [];
            $stream = $this->readerLink->rtSyncStream();
            if ($confirmAgain) {
                $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'fifo predecessor',
                    ['blob' => str_repeat('r', RtSyncStreamFrame::MAX_PART_BYTES)]));
                $stream->sendSnapshot($collection, RtSnapshotScope::whole(), staleRows: RtStaleness::staleRows($collection), announcement: 3);
                $oldCut = $stream->outgoingRevision();
            }
            [$nextLink] = $this->replacementEndpoint($peer, 'node-a', $first->nodeId, false);
            new ReflectionProperty(PeerLink::class, 'remoteIdentity')
                ->setValue($nextLink, NodeIdentity::of($first->nodeId, 'Node B', NodeRole::Master, []));
            $next = $this->openSession($peer, $nextLink, $first->nodeId);
            $this->master->applyRemoteRtSync($next->nodeId, SignalTypeConstants::RT_SYNC_UPDATED, new SignalDTO(
                new SignalSource(SignalSource::RT),
                new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                new SignalName(SignalConstants::RT_SYNC_UPDATED),
                new RtSyncUpdatedSignalData($collection, 'replica',
                    ['id' => 'replica', 'name' => str_repeat('r', RtSyncStreamFrame::MAX_PART_BYTES)], previous: $original),
            ));
            $this->master->drain();
            $this->assertNull(RtStaleness::staleSince($collection, 'replica'));
            $this->assertTrue($this->readerLink->rtSyncStream()->isWriting(), 'The confirming write still owes its final part');
            if ($confirmAgain) {
                $stream->sendSnapshot($collection, RtSnapshotScope::whole(), staleRows: RtStaleness::staleRows($collection), announcement: 4);
                $newCut = $stream->outgoingRevision();
            }
            $this->readerLink->refuseFreeze = false;
            $receipt = $lateReceipt ? $this->master->captureRtSyncReceipt($next->nodeId) : null;
            $next->session->end(PeerSessionEndReason::Left);
            $t2 = $next->rtReplicaLossAt;
            $this->assertGreaterThan($t1, $t2);
            $this->assertFalse($next->rtReplicasFrozen, 'The next visit still owes its ordered notice');
            if (!$sawFirst) {
                $this->fireReplicaFreezeRetry($loop);
            } else {
                $this->assertNull(new ReflectionProperty(DaemonManager::class, 'rtReplicaFreezeTimer')->getValue($this->master));
            }
            $events = $sawFirst ? [] : [['staleness', 'replica', $t1]];
            $events[] = ['write', 'replica', null];
            $events[] = ['staleness', 'replica', null];
            if ($refuseSecondNotice) {
                $this->readerLink->refuseFreezeAt = $t2;
            } else {
                $events[] = ['staleness', 'replica', $t2];
            }
            $firstConfirmation = RtSnapshot::row($collection, 'replica');
            if ($receipt !== null) {
                $this->master->applyRemoteRtSync($next->nodeId, SignalTypeConstants::RT_SYNC_UPDATED, new SignalDTO(
                    new SignalSource(SignalSource::RT),
                    new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                    new SignalName(SignalConstants::RT_SYNC_UPDATED),
                    new RtSyncUpdatedSignalData(
                        $collection, 'replica', ['id' => 'replica', 'name' => 'retained receipt'], previous: $firstConfirmation,
                    ),
                ), receipt: $receipt);
                $this->master->drain();
                $this->assertSame($t2, RtStaleness::staleSince($collection, 'replica'));
                $events[] = ['staleness', 'replica', $t2];
                $events[] = ['write', 'replica', null];
            }
            if ($confirmAgain && $confirmAfterRefusal) {
                [$lastLink] = $this->replacementEndpoint($peer, 'node-a', $first->nodeId, false);
                new ReflectionProperty(PeerLink::class, 'remoteIdentity')
                    ->setValue($lastLink, NodeIdentity::of($first->nodeId, 'Node B', NodeRole::Master, []));
                $last = $this->openSession($peer, $lastLink, $first->nodeId);
                $previous = RtSnapshot::row($collection, 'replica');
                $this->master->applyRemoteRtSync($last->nodeId, SignalTypeConstants::RT_SYNC_UPDATED, new SignalDTO(
                    new SignalSource(SignalSource::RT),
                    new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                    new SignalName(SignalConstants::RT_SYNC_UPDATED),
                    new RtSyncUpdatedSignalData($collection, 'replica', ['id' => 'replica', 'name' => 'confirmed again'], previous: $previous),
                ));
                $this->master->drain();
                $this->assertNull(RtStaleness::staleSince($collection, 'replica'), 'W2 is applied here while W1 still awaits credit');
                $events[] = ['write', 'replica', null];
                $events[] = ['staleness', 'replica', null];
            }
            $replicaEvents = fn (): array => array_values(array_filter(
                $this->reader->replicaEvents, static fn (array $event): bool => $event[1] === 'replica',
            ));
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            $retry = new ReflectionProperty(DaemonManager::class, 'rtReplicaFreezeTimer');
            for ($pass = 0; $pass < 128; ++$pass) {
                if (count($replicaEvents()) >= count($events) && (!$refuseSecondNotice || $retry->getValue($this->master) !== null)) {
                    break;
                }
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }
            $this->master->drain();
            if ($refuseSecondNotice) {
                $this->assertFalse($next->rtReplicasFrozen);
                if (!$confirmAfterRefusal) {
                    $events[] = ['staleness', 'replica', $t2];
                }
                $this->readerLink->refuseFreezeAt = null;
                $this->fireReplicaFreezeRetry($loop);
                $this->master->drain();
                $this->deliverToReader();
            }
            $this->assertSame($events, $replicaEvents());
            $this->assertTrue($first->rtReplicasFrozen);
            $this->assertTrue($next->rtReplicasFrozen);
            if ($confirmAgain) {
                $this->assertSame([$collection, 3, $oldCut], array_slice($this->reader->snapshotHeaders[2], 0, 3));
                $this->assertSame([$collection, 4, $newCut], array_slice($this->reader->snapshotHeaders[3], 0, 3));
                $this->assertEquals(['quiet' => $t1, 'replica' => $t1], $this->reader->snapshotHeaders[2][3]);
                $this->assertEquals(['quiet' => $t1, 'replica' => $t2], $this->reader->snapshotHeaders[3][3]);
                $this->assertSame($original, $this->reader->snapshotRows[2]['replica']);
                $this->assertSame($firstConfirmation, $this->reader->snapshotRows[3]['replica']);
            }
            $masterMarks = RtStaleness::staleRows($collection);
            $this->assertSame($confirmAgain && $confirmAfterRefusal ? null : $t2, $masterMarks['replica'] ?? null);
            $this->assertSame($t1, $masterMarks['quiet']);
            RtStaleness::clear($collection, ['replica', 'quiet']);
            $worker = new WorkerRtStalenessDeliveryTestManager();
            foreach ($this->reader->staleness as $notice) {
                $worker->handleDaemonMessage($notice);
            }
            $this->assertSame($masterMarks['replica'] ?? null, RtStaleness::staleSince($collection, 'replica'));
            $this->assertSame($masterMarks['quiet'], RtStaleness::staleSince($collection, 'quiet'));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * @param EventLoop $loop Master loop advancing the retry without waiting for wall time
     */
    private function fireReplicaFreezeRetry(EventLoop $loop): void
    {
        $timer = new ReflectionProperty(DaemonManager::class, 'rtReplicaFreezeTimer')->getValue($this->master);
        $this->assertInstanceOf(EventLoopTimer::class, $timer);
        $timer->armAt(0.0);
        $loop->tick();
    }

    /** A worker's large update crosses the master to a reading worker; applied comes only after the master queued it on. */
    public function testSourceWorkerUpdateCrossesTheMasterAndIsAnsweredOnlyAfterItsDeliveryIsQueued(): void
    {
        [$source, $sourceLink] = $this->link(1);
        $row = ['blob' => str_repeat("part \"of\" a row\n", 3000), 'count' => 3];
        $previous = ['blob' => 'before', 'count' => 2];
        $source->stream->send(new RtSyncUpdatedSignalData(
            self::COLLECTION, 'row-1', $row, 'accept-1', 'request-1', $previous, emitter: 'emitter-w1',
        ));

        $this->assertCount(1, $source->written, 'One part is out before the master answers');
        while (!end($source->written)->final) {
            $sourceLink->read();
            $this->assertFalse(Hilos::$sr->hasQueuedSignals(), 'Nothing is queued before the operation is whole');
            $sourceLink->write();
            $before = count($source->written);
            $source->read();
            $this->assertSame(RtSyncStreamStatus::Next, end($source->answers)->status);
            $this->assertCount($before + 1, $source->written, 'Each next lets exactly one more part out');
        }
        $this->assertGreaterThanOrEqual(3, count($source->written));
        $sourceLink->read();
        $this->assertTrue(Hilos::$sr->hasQueuedSignals(), 'The whole operation joins the router FIFO');
        $sourceLink->write();
        $answers = count($source->answers);
        $source->read();
        $this->assertCount($answers, $source->answers, 'Taking the final part is no answer');

        $source->stream->receive(RtSyncStreamFrame::ack($source->stream->streamId, 9, 0, RtSyncStreamStatus::Applied));
        $source->stream->receive(RtSyncStreamFrame::ack($source->stream->streamId, 1, 0, RtSyncStreamStatus::Applied));
        $this->assertFalse($source->stream->isIdle(), 'An answer to another position applies nothing');

        $this->master->drain();
        $this->assertTrue($this->readerLink->hasPendingWrite(), 'The reading worker\'s stream took the operation');
        $sourceLink->write();
        $source->read();
        $this->assertSame(RtSyncStreamStatus::Applied, end($source->answers)->status);
        $this->assertTrue($source->stream->isIdle());

        $this->deliverToReader();
        $this->assertCount(1, $this->reader->delivered);
        $operation = $this->reader->delivered[0];
        $data = $operation->signalData();
        $this->assertInstanceOf(RtSyncUpdatedSignalData::class, $data);
        $this->assertSame([$row, $previous, 'accept-1', 'request-1', 'emitter-w1', null], [$data->row, $data->previous, $data->origin,
            $data->originRequestId, $data->emitter, $operation->originNodeId]);
        $this->assertTrue($this->readerLink->rtSyncStream()->isIdle(), 'The reading worker answered applied');

        $stale = $this->staleFrame();
        $source->writeRaw(new WorkerRtSyncStreamDTO($stale));
        $sourceLink->read();
        $this->assertFalse(Hilos::$sr->hasQueuedSignals(), 'A part of another generation is not read');
        $this->assertFalse($sourceLink->hasPendingWrite(), 'and is not answered');
    }

    /**
     * A snapshot the master puts into a worker's stream stands behind the writes the stream took before
     * it, over the socket pair as on the stream alone: the snapshot a reader asks for while a write too
     * long for one part is still on its way goes out only behind the write's last part, where a frame
     * written to the socket directly would have gone between its parts. A request for a collection the
     * worker does not read is not answered.
     */
    public function testAnAskedForSnapshotReachesTheWorkerBehindTheLastPartOfTheWriteTakenBeforeIt(): void
    {
        $this->readerLink->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
        $this->master->drain();
        $this->reader->send(new WorkerRtSnapshotRequestDTO(self::COLLECTION));
        $this->reader->send(new WorkerRtSnapshotRequestDTO('notReadThere'));
        $this->readerLink->read();
        $this->master->drain();
        $this->reader->received = [];
        $this->readerLink->write();
        $this->reader->read();
        $this->assertSame([WorkerRtSyncStreamDTO::class], $this->reader->received,
            'Only the write\'s first part is out: the snapshot waits behind its last');

        for ($round = 0; $round < 64 && count($this->reader->applied) < 2; $round++) {
            $this->readerLink->read();
            $this->master->drain();
            $this->readerLink->write();
            $this->reader->read();
        }

        $this->assertSame(['write row-1', 'snapshot ' . self::COLLECTION], $this->reader->applied);
        $this->readerLink->read();
        $this->assertTrue($this->readerLink->rtSyncStream()->isIdle(), 'The reader answered both, and nothing else was sent');
    }

    /**
     * The master's dispatch rounds advance the process arena's shared retirement on their share:
     * a release no write door retired itself keeps the dispatch cued until the rounds end it. It
     * cues the pass wake, not the signal predicate: a walk of the dispatch until no signal is
     * runnable retires nothing, so with the backlog in that predicate it would never end.
     */
    public function testDispatchRoundsRetireTheArenasBacklogOnTheirShare(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $arena = RtRowArena::process();
            RtRowValues::fromNative(array_fill(0, 2000, str_repeat('backlog ', 40)))->release();
            $this->assertTrue($arena->hasPendingRetirement());
            $this->assertTrue($loop->hasReadyWork(), 'Pending retirement keeps the dispatch cued');

            $signals = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
            $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
            $walks = 0;
            do {
                $signals->invoke($this->master);
                $this->assertLessThan(1000, ++$walks, 'A walk until no signal is runnable ends under a backlog');
            } while ($runnable->invoke($this->master));
            $this->assertTrue($arena->hasPendingRetirement(), 'The signal walk retires nothing');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            $passes = 0;
            while ($arena->hasPendingRetirement()) {
                $dispatch->invoke($this->master);
                $this->assertTrue(!$arena->hasPendingRetirement() || $loop->hasReadyWork(),
                    'A remainder the deadline leaves keeps the dispatch cued');
                $this->assertLessThan(1000, ++$passes, 'The dispatch rounds retire the backlog');
            }
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    public function testTheLastStalenessReaderReleasesItsOldMapOnTheProcessBudget(): void
    {
        $ids = [];
        for ($position = 0; $position < RtWorkBudget::DEFAULT_STEPS * 3; ++$position) {
            $ids[] = 'mark-' . $position;
        }
        RtStaleness::mark(self::COLLECTION, $ids, 12.0);
        $reader = RtStaleness::capture(self::COLLECTION);
        RtStaleness::install(self::COLLECTION, []);
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget());
        }
        $this->assertSame(12.0, $reader($ids[array_key_last($ids)]));
        unset($reader);
        $this->assertTrue(RtNativeRetirement::hasPending());
        RtNativeRetirement::advanceProcessShare(new RtWorkBudget(1));
        $this->assertTrue(RtNativeRetirement::hasPending());

        $loop = new EventLoop();
        $ran = false;
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        try {
            $loop->registerRead($pair[0], static function (Socket $socket) use (&$ran): void {
                $ran = socket_read($socket, 1) === 'x';
            });
            socket_write($pair[1], 'x');
            $loop->tick();
            $this->assertTrue($ran);
            $this->assertTrue(RtNativeRetirement::hasPending());
        } finally {
            $loop->close();
            socket_close($pair[0]);
            socket_close($pair[1]);
        }

        $passes = 0;
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advanceProcessShare(new RtWorkBudget());
            $this->assertLessThan(count($ids), ++$passes);
        }
        $this->assertNull(RtStaleness::staleSince(self::COLLECTION));
    }

    public function testFirstCopyReadinessYieldsToAnIndependentWorkerRead(): void
    {
        [, , , , $peer] = $this->peerLinks();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $row = ['id' => 'first-copy', 'name' => 'replica'];
        RtSnapshot::replace($collection, [$row['id'] => $row]);
        $gate = $this->master->rtCopyConfirmation();
        $gate->awaitPeers(true);
        $gate->announce([self::COLLECTION, $collection], [], null);
        $queue = new ReflectionMethod(DaemonManager::class, 'queueReplicaFreezeReadiness');
        $gate->observeReplicaFreezeReadiness(fn (string $key, int $through) => $queue->invoke($this->master, $key, $through));
        $cohort = new RtReplicaCohort();
        $cohort->add('unrelated-collection', 'replica');
        $sessions = [];
        for ($position = 0; $position < RtWorkBudget::DEFAULT_STEPS; ++$position) {
            $session = new PeerNodeSession($peer, 'lost-' . $position, '0000000000000001', 'readiness', static fn () => null);
            $gate->holdReplicaFreeze($session, $cohort->capture());
            $sessions[] = $session;
        }

        [$other, $otherLink] = $this->link(3);
        $loop = new EventLoop();
        $independent = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
        try {
            $checked = new ReflectionProperty($gate, 'replicaFreezeChecked');
            $revision = $this->readerLink->rtSyncStream()->outgoingRevision();
            $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION, $collection], [], 2));
            $this->readerLink->read();
            self::assertArrayNotHasKey($collection, $checked->getValue($gate));
            self::assertSame($revision, $this->readerLink->rtSyncStream()->outgoingRevision());

            $work = new ReflectionProperty(DaemonManager::class, 'rtWork')->getValue($this->master);
            $lanes = new ReflectionProperty(RtWorkScheduler::class, 'lanes');
            $shares = $lanes->getValue($work);
            $shares[RtWorkLane::Ordinary->name] = new RtWorkBudget(1);
            $lanes->setValue($work, $shares);
            $this->master->drain();
            self::assertSame(1, $checked->getValue($gate)[$collection]);
            self::assertSame($revision, $this->readerLink->rtSyncStream()->outgoingRevision());

            $independent->registerRead($otherLink->getSocket(), $otherLink->read(...));
            $other->send(new WorkerSourceInterestDTO([], [], 1));
            $independent->tick();
            self::assertSame(1, new ReflectionProperty(WorkerClient::class, 'sourceInterestNumber')->getValue($otherLink));
            self::assertSame(1, $checked->getValue($gate)[$collection]);

            for ($pass = 0; $pass < RtWorkBudget::DEFAULT_STEPS && count($this->reader->snapshotRows) < 2; ++$pass) {
                $work->beginPass();
                $this->master->drain();
                $this->deliverToReader();
            }
            self::assertSame(count($sessions), $checked->getValue($gate)[$collection]);
            self::assertSame($revision + 1, $this->readerLink->rtSyncStream()->outgoingRevision());
            self::assertSame([$row['id'] => $row], $this->reader->snapshotRows[1]);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $independent->close();
            $loop->close();
        }
    }

    #[TestWith(['publish'])]
    #[TestWith(['cancel'])]
    #[TestWith(['close'])]
    public function testTheImportDetachesItsPreparedMarksAtTheOriginalRevision(string $ending): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        RtSnapshot::replace($collection, ['swept' => ['id' => 'swept', 'name' => 'old']]);
        $ids = ['swept'];
        for ($position = 0; $position < RtWorkBudget::DEFAULT_STEPS * 3; ++$position) {
            $ids[] = 'mark-' . $position;
        }
        RtStaleness::mark($collection, $ids, 12.0);
        $import = RtSnapshot::stage($collection, RtSnapshotScope::whole(), 1);
        $import->finishInput();
        $this->assertSame(RtSnapshotStatus::Building, $import->advance(new RtWorkBudget(1)));
        $passes = 0;
        do {
            $status = $import->advance(new RtWorkBudget());
            $this->assertLessThan(count($ids), ++$passes);
        } while ($status === RtSnapshotStatus::Building);
        $this->assertGreaterThan(1, $passes);
        $this->assertSame(RtSnapshotStatus::Ready, $status);
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget());
        }
        if ($ending === 'publish') {
            RtStaleness::mark($collection, ['mark-0'], 6.0);
            $import->publish();
            $this->assertNotNull(RtSnapshot::row($collection, 'swept'));
            do {
                $status = $import->advance(new RtWorkBudget());
                $this->assertLessThan(count($ids), ++$passes);
            } while ($status === RtSnapshotStatus::Building);
            $this->assertSame(RtSnapshotStatus::Ready, $status);
            $import->publish();
            $this->assertNull(RtSnapshot::row($collection, 'swept'));
            $this->assertNull(RtStaleness::staleSince($collection, 'swept'));
            $this->assertSame(6.0, RtStaleness::staleSince($collection, 'mark-0'));
            $this->assertSame(12.0, RtStaleness::staleSince($collection, 'mark-1'));
        } elseif ($ending === 'cancel') {
            $import->cancel();
            $this->assertSame(RtSnapshotStatus::Canceled, $import->advance(new RtWorkBudget()));
        } else {
            unset($import);
        }
        $this->assertTrue(RtNativeRetirement::hasPending());
        RtNativeRetirement::advanceProcessShare(new RtWorkBudget(1));
        $this->assertTrue(RtNativeRetirement::hasPending());
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget());
            $this->assertLessThan(count($ids), ++$passes);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSparseSnapshotPublicationKeepsItsSingleLiveRowAndMark(bool $keepFirst): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $kept = 'kept';
        $retained = [$kept => ['id' => $kept, 'name' => 'live']];
        $swept = [];
        for ($position = 0; $position < RtWorkBudget::DEFAULT_STEPS * 2; ++$position) {
            $id = 'swept-' . $position;
            $swept[$id] = ['id' => $id, 'name' => 'replica'];
        }
        RtSnapshot::replace($collection, $keepFirst ? $retained + $swept : $swept + $retained);
        $firstSwept = array_key_first($swept);
        RtStaleness::mark($collection, [$kept, $firstSwept], 12.0);
        $import = RtSnapshot::stage($collection, RtSnapshotScope::whole(), 1, leavesOut: static fn (string $id): bool => $id === $kept);
        $import->finishInput();
        $budget = new RtWorkBudget(1);
        self::assertSame(RtSnapshotStatus::Building, $import->advance($budget));
        self::assertSame(1, $budget->usedSteps());
        self::assertCount(count($swept) + 1, $runtime->rows);
        for ($pass = 0; $pass < RtWorkBudget::DEFAULT_STEPS * 8; ++$pass) {
            if ($import->advance(new RtWorkBudget()) === RtSnapshotStatus::Ready) {
                break;
            }
        }
        self::assertSame(RtSnapshotStatus::Ready, $import->advance(new RtWorkBudget(0)));
        self::assertSame(1, new ReflectionProperty(RtSnapshotImport::class, 'candidate')->getValue($import)->count());
        $import->publish();
        self::assertSame([$kept], $runtime->rows->keys());
        self::assertSame($retained[$kept], RtSnapshot::row($collection, $kept));
        self::assertSame(12.0, RtStaleness::staleSince($collection, $kept));
        self::assertNull(RtStaleness::staleSince($collection, $firstSwept));
    }

    public function testReceivingIpcEofTransfersStagedRowsAndLiveHistoryToProcessRetirement(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $consumer = SourceConsumer::agent('receiving_snapshot:1');
        SourceInterestRegistry::register(SourceChange::KIND_RT, $collection, $consumer);
        $worker = new WorkerRtStalenessDeliveryTestManager();
        $announcement = 1;
        new ReflectionProperty(WorkerManager::class, 'rtInterestAddedAt')->setValue($worker, [$collection => $announcement]);
        new ReflectionProperty(WorkerManager::class, 'rtPassRunning')->setValue($worker, true);
        [$client, $sender] = $this->receivingWorkerIpc();
        [$independent, $otherSender] = $this->receivingWorkerIpc();
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $client);
        $loop = new EventLoop();
        try {
            $sentFinal = false;
            $master = new RtSyncStreamChannel(
                function (RtSyncStreamFrame $frame) use ($sender, &$sentFinal): void {
                    $this->writeWorkerIpc($sender, new WorkerRtSyncStreamDTO($frame));
                    $sentFinal = $frame->final;
                },
                static fn (): null => null,
            );
            $survivor = 'kept';
            $new = ['id' => $survivor, 'ownerId' => 'peer', 'name' => 'offered'];
            RtSnapshot::replace($collection, [$survivor => $new]);
            $master->sendSnapshot($collection, RtSnapshotScope::sets(['peer']), announcement: $announcement);
            self::assertTrue($sentFinal, 'The sender has given the receiver its complete input');

            $receiver = new DaemonManagerRtSyncPeerTestRtContext();
            $receiver->configure();
            Hilos::$rt = $receiver;
            $firstRemoved = 'old-0';
            $rows = [$survivor => [...$new, 'name' => 'original']];
            for ($position = 0; $position < RtWorkBudget::DEFAULT_STEPS * 3; ++$position) {
                $id = 'old-' . $position;
                $rows[$id] = ['id' => $id, 'ownerId' => 'peer', 'name' => 'replica'];
            }
            RtSnapshot::replace($collection, $rows);
            $client->read();
            while (($message = $client->getNextMessage()) !== null) {
                $worker->handleDaemonMessage($message);
            }
            $channelProperty = new ReflectionProperty(WorkerManager::class, 'rtSyncStream');
            $channel = $channelProperty->getValue($worker);
            $watchers = new ReflectionProperty(RtStates::class, 'stagings');
            $swept = new ReflectionProperty(RtSnapshotImport::class, 'swept');
            $import = null;
            for ($pass = 0; $pass < RtWorkBudget::DEFAULT_STEPS * 64; ++$pass) {
                $channel->pump(new RtWorkBudget(1));
                foreach ($watchers->getValue($receiver->setRows) ?? [] as $staging => $_) {
                    if ($swept->getValue($staging)->count() >= RtWorkBudget::DEFAULT_STEPS) {
                        $import = $staging;
                        break 2;
                    }
                }
            }
            unset($staging);
            self::assertInstanceOf(RtSnapshotImport::class, $import);
            $sweptRow = WeakReference::create($swept->getValue($import)->current($firstRemoved));
            for ($position = 0; $position < RtWorkBudget::DEFAULT_STEPS; ++$position) {
                $id = 'local-' . $position;
                $receiver->setRows->add(DaemonManagerRtSyncPeerTestSetState::fromRow(['id' => $id, 'ownerId' => 'local', 'name' => 'live']));
            }
            $history = new ReflectionProperty(RtSnapshotImport::class, 'history')->getValue($import);
            self::assertSame(RtWorkBudget::DEFAULT_STEPS, $history->count());
            $historyRow = WeakReference::create($history->bottom()[3]);
            $closedChannel = WeakReference::create($channel);
            unset($channel, $history, $import);
            self::assertSame('original', RtSnapshot::row($collection, $survivor)['name']);

            socket_shutdown($sender);
            $client->read();
            self::assertTrue($client->isConnectionLost());
            new ReflectionMethod(WorkerManager::class, 'checkDaemonLiveness')->invoke($worker, 0.0);
            self::assertTrue($channelProperty->getValue($worker) === null, 'The worker clears its exact IPC stream on EOF');
            $portion = new RtWorkBudget(1);
            RtNativeRetirement::advanceProcessShare($portion);
            self::assertSame(1, $portion->usedSteps());
            self::assertNotNull($sweptRow->get());
            self::assertNotNull($historyRow->get());

            $other = new WorkerRtStalenessMessageDTO($collection, ['independent'], 13.0);
            $loop->registerRead($independent->getSocket(), $independent->read(...));
            $this->writeWorkerIpc($otherSender, $other);
            $loop->tick();
            self::assertEquals($other, $independent->getNextMessage());
            self::assertTrue(RtNativeRetirement::processHasPending());
            for ($pass = 0; RtNativeRetirement::processHasPending(); ++$pass) {
                self::assertLessThan(2048, $pass);
                RtNativeRetirement::advanceProcessShare(new RtWorkBudget());
            }
            self::assertTrue($closedChannel->get() === null, 'The closed channel leaves after process retirement');
            self::assertTrue($sweptRow->get() === null, 'The last staged sweep value leaves after process retirement');
            self::assertTrue($historyRow->get() === null, 'The last queued history value leaves after process retirement');
            self::assertSame('original', RtSnapshot::row($collection, $survivor)['name']);
            self::assertNotNull(RtSnapshot::row($collection, $firstRemoved));
        } finally {
            $loop->close();
            $independent->close();
            $client->close();
            SourceInterestRegistry::releaseConsumer($consumer);
        }
    }

    /** @return array{WorkerDaemonClient, Socket} Receiving IPC client and its controlled sender */
    private function receivingWorkerIpc(): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        $this->sockets[] = $pair[1];
        $client = new WorkerDaemonClient();
        new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($client, $pair[0]);
        new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($client, DaemonConnectionState::CONNECTED);
        return [$client, $pair[1]];
    }

    /**
     * @param Socket $sender Physical daemon writer for the receiving worker
     * @param WorkerDTO $message Original IPC frame
     */
    private function writeWorkerIpc(Socket $sender, WorkerDTO $message): void
    {
        $bytes = $message->toJson() . "\n";
        self::assertSame(strlen($bytes), socket_write($sender, $bytes));
    }

    public function testPublicationChecksOnlyAPortionOfLaterReplicaLossesPerPass(): void
    {
        $previousRt = Hilos::$rt;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $losses = [];
        try {
            $import = RtSnapshot::stage($collection, RtSnapshotScope::whole(), 1);
            $import->finishInput();
            do {
                $status = $import->advance(new RtWorkBudget());
            } while ($status === RtSnapshotStatus::Building);
            $this->assertSame(RtSnapshotStatus::Ready, $status);
            $origins = $this->master->getAgentManagerDaemon()->rtReplicaOriginMap();
            $visits = 0;
            $covers = static function (string $key) use (&$visits): bool {
                ++$visits;
                return $key === 'another-collection';
            };
            for ($offset = 0; $offset < RtWorkBudget::DEFAULT_STEPS; ++$offset) {
                $losses[] = RtStaleness::beginReplicaLoss($origins, 'node-' . $offset, 12.0, $covers);
            }

            $import->publish();
            $this->assertSame(0, $visits);
            $this->assertSame(RtSnapshotStatus::Building, $import->advance(new RtWorkBudget(1)));
            $this->assertSame(1, $visits);
            do {
                $status = $import->advance(new RtWorkBudget());
            } while ($status === RtSnapshotStatus::Building);
            $this->assertSame(RtSnapshotStatus::Ready, $status);
            $this->assertSame(count($losses), $visits);
            $import->publish();
            $this->assertSame(RtSnapshotStatus::Published, $import->advance(new RtWorkBudget()));
            $this->assertSame(count($losses), $visits);
        } finally {
            unset($losses);
            RtStaleness::reset();
            Hilos::$rt = $previousRt;
        }
    }

    /**
     * With the master's loop attached, the stream is pumped on its RT share: a dispatch pass that
     * still has time opens a fresh share each round, so it carries more than one ordinary share of
     * streamed operations instead of idling until the next pass. The pass bound is the measure.
     */
    public function testADispatchPassWithTimeLeftCarriesMoreThanOneShareOfStreamedOperations(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $row = [];
            for ($field = 1; $field <= 48; $field++) {
                $row['field' . $field] = $field;
            }
            $operations = 8;
            for ($id = 1; $id <= $operations; $id++) {
                $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-' . $id, $row));
            }
            $this->assertCount($operations, $source->written, 'Small operations go out without waiting for answers');
            $sourceLink->read();

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            $passes = 0;
            while (count($source->answers) < $operations && $passes < 64) {
                $dispatch->invoke($this->master);
                ++$passes;
                $sourceLink->write();
                $source->read();
                $this->deliverToReader();
            }

            $this->assertSame(array_fill(0, $operations, RtSyncStreamStatus::Applied),
                array_map(static fn (RtSyncStreamFrame $answer) => $answer->status, $source->answers),
                'Every operation is answered within the bounded passes; one share per pass answered none of them');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A worker's RT write and the signal it sends right after reach a reading worker in that order,
     * also when the master's effect queue is busy: the link parses nothing behind the streamed part
     * until the master has read it, so the write joins the router FIFO ahead of the signal.
     */
    public function testAStreamedWriteStaysAheadOfTheWorkersNextSignalOnABusyMaster(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });
            $this->assertLessThan(256, $busy, 'An older effect is still queued');

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
            $source->send(new WorkerPageAccessReassessConnectionsMessageDTO(['accept-1']));
            $sourceLink->read();
            $this->assertFalse(Hilos::$sr->hasQueuedSignals(), 'The signal waits behind the part the master has not read');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 2; $pass++) {
                $dispatch->invoke($this->master);
                $sourceLink->read();
                $this->deliverToReader();
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerPageAccessReassessConnectionsMessageDTO::class], $this->reader->received,
                'The reading worker gets the write before the signal sent after it');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A worker's RT write and the DB sync frames it sends right after reach a reading worker in that order,
     * also when the master's effect queue is busy: the link holds the DB sync behind the streamed part until
     * the master has read it, so the RT write joins the router FIFO ahead of the DB sync.
     */
    public function testAStreamedWriteStaysAheadOfTheWorkersNextDbSyncOnABusyMaster(): void
    {
        $loop = new EventLoop();
        try {
            $this->subscribeReaderToDbCollection();
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });
            $this->assertLessThan(256, $busy, 'An older effect is still queued');

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
            $source->send(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(self::DB_COLLECTION, '1', ['id' => 1])));
            $source->send(new WorkerDbSyncClearedMessageDTO(new DbSyncClearedSignalData(self::DB_COLLECTION)));
            $sourceLink->read();
            $this->assertFalse(Hilos::$sr->hasQueuedSignals(), 'The DB sync waits behind the part the master has not read');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 3; $pass++) {
                $dispatch->invoke($this->master);
                $sourceLink->read();
                $this->deliverToReader();
            }

            $this->assertSame(
                [WorkerRtSyncStreamDTO::class, WorkerDbSyncCreatedMessageDTO::class, WorkerDbSyncClearedMessageDTO::class],
                $this->reader->received,
                'The reading worker gets the write before the DB sync sent after it',
            );
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A worker's word that an agent's work is done waits on the master for a part it has not read, as a
     * signal does: a command reply and the report of a stopped agent the worker wrote behind the part,
     * and behind the access re-decisions - by connection and by session - that wait for it, are handled
     * only once the master has read the write - the master starts the agent elsewhere on the report. The report of the same agent's start,
     * written behind its stop, waits behind it; the re-decision reaches the reading worker behind the write.
     */
    public function testACommandReplyAndAStopReportWaitForAPartTheMasterHasNotRead(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $agents->addAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, $agent, 1, false);
            $agents->handleAgentStarted(new WorkerAgentStartedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE,
                RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
            $source->send(new WorkerPageAccessReassessConnectionsMessageDTO(['accept-1']));
            $source->send(new WorkerAgentMessageDTO(null, new SignalDTO(new SignalSource(SignalSource::DAEMON),
                new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_SESSION), new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_SESSION),
                new PageAccessReassessSessionSignalData(hash('sha256', 'session-1')))));
            $source->send(new WorkerAgentMessageDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE, new SignalDTO(
                new SignalSource(SignalSource::AGENT, RtSyncStreamTransportTestAgent::AGENT_TYPE),
                new SignalType(SignalTypeConstants::COMMAND_REPLY), new SignalName('cid-1'), CommandReplyDTO::ok('cid-1'),
            )));
            $source->send(new WorkerAgentStoppedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $source->send(new WorkerAgentStartedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE, RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $agent->heard = [];
            $sourceLink->read();

            $this->assertTrue($sourceLink->rtSyncStream()->isReading(), 'The master has not read the part yet');
            $this->assertTrue($agents->hasAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE), 'The stop report waits behind the part');
            $this->assertSame([], $agent->heard, 'Neither the stop nor the start written behind it is handled yet');
            $this->assertFalse(Hilos::$sr->hasQueuedSignals(), 'The re-decisions and the reply wait behind the part the master has not read');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            $replyQueued = false;
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 2; $pass++) {
                $dispatch->invoke($this->master);
                $sourceLink->read();
                $replyQueued = $replyQueued || $this->routerHolds(SignalTypeConstants::COMMAND_REPLY);
                $this->deliverToReader();
            }

            $this->assertTrue($replyQueued, 'The reply is queued once the master has read the part');
            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerPageAccessReassessConnectionsMessageDTO::class], $this->reader->received,
                'The reading worker gets the write before the re-decision sent after it');
            $this->assertFalse($agents->hasAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE), 'The stop report is handled');
            $this->assertSame([RtSyncStreamTransportTestAgent::STOPPED], $agent->heard,
                'The stop is handled once the master has read the write, and the start written behind it after the stop');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * The release of what a stopped agent owned in RT, which the worker wrote behind the part of the
     * agent's write, waits for that part like the report of its stop: the master keeps the agent's claim
     * while it has not read the part, and lets it go only once its dispatch has handed the write on - so
     * the agent's last write is still this node's to announce.
     */
    public function testAReleaseOfAnAgentsRtSourcesWaitsForAPartTheMasterHasNotRead(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE,
                [self::COLLECTION]));
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
            $source->send(new WorkerRtSourceReleasedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $sourceLink->read();

            $this->assertTrue($sourceLink->rtSyncStream()->isReading(), 'The master has not read the part yet');
            $this->assertTrue($agents->rtNodeSourceMap()->owns(self::COLLECTION), 'The release waits behind the part');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && $this->reader->received === []; $pass++) {
                $dispatch->invoke($this->master);
                $sourceLink->read();
                $this->deliverToReader();
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class], $this->reader->received, 'The write is handed on');
            $this->assertFalse($agents->rtNodeSourceMap()->owns(self::COLLECTION), 'The claim goes behind the write');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * The response to a browser's handshake, which the worker wrote behind the part of the write of the
     * socket's connection row, waits on the master for that part as a signal does: the browser joins its
     * groups on the response, and the worker of a group judges the socket by its copy of the row. The master
     * queues the response behind the write, which its dispatch hands on to the reading worker ahead of it;
     * the rotation ticket the worker wrote to the same socket behind the response waits behind it, and an
     * answer to another socket is queued at once.
     */
    public function testAHandshakeResponseWaitsForAPartTheMasterHasNotReadAndTheSocketsTicketBehindIt(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
            $source->send($this->answerSocket('handshake', 'accept-1', new HandshakeResponseSignalData()));
            $source->send($this->answerSocket('ticket', 'accept-1', new SystemSignalDTO('ticket')));
            $source->send($this->answerSocket('answer', 'accept-2', new SystemSignalDTO('answer')));
            $sourceLink->read();

            $this->assertTrue($sourceLink->rtSyncStream()->isReading(), 'The master has not read the part yet');
            $this->assertSame(['answer accept-2'], $this->master->router->queued, 'Only the answer to the other socket is queued');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && $this->reader->received === []; $pass++) {
                $dispatch->invoke($this->master);
                $sourceLink->read();
                $this->deliverToReader();
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class], $this->reader->received, 'The write is handed on');
            $this->assertSame(['answer accept-2', SignalTypeConstants::RT_SYNC_CREATED, 'handshake accept-1', 'ticket accept-1'],
                $this->master->router->queued, 'The response and the ticket behind it are queued behind the write');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A write too long for one part, and the signal the worker wrote right behind its last part: the
     * master streams the write on to a reading worker part by part, each after the reader's `next`,
     * and writes the signal to that worker only behind the last part - so the reader takes the write
     * whole before the signal and holds the signal until the write is applied.
     */
    public function testATwoPartWriteReachesAReadingWorkerWholeBeforeTheSignalSentAfterIt(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $this->reader->received = [];
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
            for ($pass = 0; $pass < 64 && !end($source->written)->final; $pass++) {
                $sourceLink->read();
                $dispatch->invoke($this->master);
                $sourceLink->write();
                $source->read();
            }
            $this->assertCount(2, $source->written, 'The write takes two parts');
            $source->send(new WorkerPageAccessReassessConnectionsMessageDTO(['accept-1']));

            for ($pass = 0; $pass < 64 && count($this->reader->received) < 3; $pass++) {
                $sourceLink->read();
                $dispatch->invoke($this->master);
                $sourceLink->write();
                $source->read();
                $this->deliverToReader();
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, WorkerPageAccessReassessConnectionsMessageDTO::class],
                $this->reader->received, 'The reading worker gets both parts of the write before the signal sent after it');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A write too long for one part, and the DB sync frames the worker wrote right behind its last part:
     * the master streams the write on to a reading worker part by part, each after the reader's `next`,
     * and writes the DB sync frames to that worker only behind the last part.
     */
    public function testATwoPartWriteReachesAReadingWorkerWholeBeforeTheDbSyncSentAfterIt(): void
    {
        $loop = new EventLoop();
        try {
            $this->subscribeReaderToDbCollection();
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
            for ($pass = 0; $pass < 64 && !end($source->written)->final; $pass++) {
                $sourceLink->read();
                $dispatch->invoke($this->master);
                $sourceLink->write();
                $source->read();
            }
            $this->assertCount(2, $source->written, 'The write takes two parts');
            $source->send(new WorkerDbSyncCreatedMessageDTO(new DbSyncCreatedSignalData(self::DB_COLLECTION, '1', ['id' => 1])));
            $source->send(new WorkerDbSyncClearedMessageDTO(new DbSyncClearedSignalData(self::DB_COLLECTION)));

            for ($pass = 0; $pass < 64 && count($this->reader->received) < 4; $pass++) {
                $sourceLink->read();
                $dispatch->invoke($this->master);
                $sourceLink->write();
                $source->read();
                $this->deliverToReader();
            }

            $this->assertSame(
                [
                    WorkerRtSyncStreamDTO::class,
                    WorkerRtSyncStreamDTO::class,
                    WorkerDbSyncCreatedMessageDTO::class,
                    WorkerDbSyncClearedMessageDTO::class,
                ],
                $this->reader->received,
                'The reading worker gets both parts of the write before the DB sync sent after it',
            );
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * Only what a worker hands to an agent or to its pages waits for a write streamed to it: an
     * agent's stop the master writes while a two-part write waits for the reader's `next` goes at
     * once, ahead of the write's last part.
     */
    public function testAnAgentStopDoesNotWaitForTheCreditOfAWriteStreamedToTheWorker(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $this->reader->received = [];
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');

            $this->readerLink->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
            $dispatch->invoke($this->master);
            $this->readerLink->sendAgentStop(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 3; $pass++) {
                $this->deliverToReader();
                $dispatch->invoke($this->master);
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, AgentStopDTO::class, WorkerRtSyncStreamDTO::class], $this->reader->received,
                'The stop does not wait for the write\'s last part');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A signal to an agent waits on the reading worker's link behind a two-part write, and the master
     * stops that agent right after it: the stop goes behind the signal, so the worker never stops the
     * agent ahead of a signal sent to it before. The stop of an agent no signal waits for goes at once.
     */
    public function testAStopOfAnAgentWhoseSignalWaitsForAWriteGoesBehindTheSignal(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $this->hostOnReader();
            $this->reader->received = [];
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');

            $this->readerLink->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
            $dispatch->invoke($this->master);
            $this->master->worker->sendSignalToAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, null,
                new DaemonAgentMessageDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE, new SignalDTO(
                    new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
                    new SignalName('after-the-write'), new SignalData(),
                )));
            $this->readerLink->sendAgentStop(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            $this->readerLink->sendAgentStop('stream_bystander');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 5; $pass++) {
                $this->deliverToReader();
                $dispatch->invoke($this->master);
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, AgentStopDTO::class, WorkerRtSyncStreamDTO::class,
                DaemonAgentMessageDTO::class, AgentStopDTO::class], $this->reader->received,
                'The stop of the agent the signal waits for goes behind the signal, the other stop at once');
            $this->assertSame(['stream_bystander', RtSyncStreamTransportTestAgent::AGENT_TYPE], $this->reader->stopped,
                'The stop that goes at once is the one of the agent no signal waits for');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A signal to an agent waits on the reading worker's link behind a two-part write, and the master's
     * re-hydrate verdict for that agent follows it: the verdict goes behind the signal, as it stood
     * before, and not ahead of a signal sent to the agent earlier.
     */
    public function testAReHydrateVerdictForAnAgentWhoseSignalWaitsForAWriteGoesBehindTheSignal(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $this->hostOnReader();
            $this->reader->received = [];
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');

            $this->readerLink->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
            $dispatch->invoke($this->master);
            $this->master->worker->sendSignalToAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, null,
                new DaemonAgentMessageDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE, new SignalDTO(
                    new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM),
                    new SignalName('after-the-write'), new SignalData(),
                )));
            $this->readerLink->sendDbReHydrateComplete(new DbReHydrateCompleteDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE, true));
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 4; $pass++) {
                $this->deliverToReader();
                $dispatch->invoke($this->master);
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, DaemonAgentMessageDTO::class,
                DbReHydrateCompleteDTO::class], $this->reader->received, 'The verdict goes behind the signal sent to its agent before it');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A write too long for one part waits on the reading worker's link for its next part's credit, and the
     * master starts an agent there: the new instance reads and writes the rows an old one wrote, so the
     * start goes only behind the write's last part, and a stop of the same agent goes behind the start.
     */
    public function testAnAgentStartReachesTheWorkerOnlyBehindTheLastPartOfAWriteStreamedToIt(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $this->reader->received = [];
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');

            $this->readerLink->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
            $dispatch->invoke($this->master);
            $this->readerLink->sendAgentStart('stream_newcomer');
            $this->readerLink->sendAgentStop('stream_newcomer');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 4; $pass++) {
                $this->deliverToReader();
                $dispatch->invoke($this->master);
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, AgentStartDTO::class, AgentStopDTO::class],
                $this->reader->received, 'The start goes behind the write\'s last part, and the stop behind the start');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * @return iterable<string, array{bool, bool}> Whether the master asked for the stop, and whether the start was asked
     *     for before the report or after it
     */
    public static function startsHeldForAStopReport(): iterable
    {
        yield 'asked before the report' => [true, true];
        yield 'asked while the write read before the report settles' => [true, false];
        yield 'stopped unasked, the start asked while the write read before the report settles' => [false, false];
    }

    /**
     * An agent stopped on one worker - by the master, or by itself with nobody asking - wrote a row too long for one
     * part, and the master read the report of its stop while that write still waited in its router: the start it held
     * for the report, or one asked for while the write still waits, goes to another worker only once the dispatch has
     * handed the write to that worker's stream, so it reaches the worker behind the write's last part - the new
     * instance never reads the row without what the old one wrote.
     *
     * @param bool $stopAsked Whether the master asked for the stop
     * @param bool $askedBeforeReport Whether the start was asked for before the master read the report
     */
    #[DataProvider('startsHeldForAStopReport')]
    public function testAStartHeldForAStopReportReachesAnotherWorkerOnlyBehindTheLastPartOfTheOldInstancesWrite(
        bool $stopAsked,
        bool $askedBeforeReport,
    ): void {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $origin = SignalDispatcherFixture::direct();
            $originReference = WeakReference::create($origin);
            $notifications = [];
            $notify = static function (?SignalDispatch $dispatch) use (&$notifications): void {
                $notifications[] = $dispatch;
            };
            $agents->afterStreamedWrites($notify, $origin);
            $this->assertSame([$origin], $notifications, 'A clear barrier keeps the synchronous caller');
            $notifications = [];

            // The other agent keeps the stopping one's worker the busier, so the start picks the reading worker.
            foreach ([RtSyncStreamTransportTestAgent::AGENT_TYPE, 'stream_neighbour'] as $agentId) {
                $agent = new RtSyncStreamTransportTestAgent();
                $agent->setWorkerClient($sourceLink);
                $agents->addAgent($agentId, $agent, 1, false);
            }
            if ($stopAsked) {
                $this->master->worker->stopHere(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            }
            if ($askedBeforeReport) {
                $this->master->worker->startHere(RtSyncStreamTransportTestAgent::AGENT_TYPE);
                $this->assertTrue($this->master->worker->isAgentAwaitingStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            }
            $this->reader->received = [];

            $this->streamTwoPartWrite($source, $sourceLink);
            $source->send(new WorkerAgentStoppedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $sourceLink->read();
            $this->assertSame([$stopAsked, !$stopAsked], [
                $sourceLink->awaitsStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE),
                $agents->hasAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE),
            ], 'The report waits behind the last part the master has not read: a stop asked for is still awaited, and an'
                . ' agent that stopped unasked is still on the roster');
            $this->drain($sourceLink->rtSyncStream());
            $sourceLink->read();

            $this->assertSame([false, false], [
                $sourceLink->awaitsStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE),
                $agents->hasAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE),
            ], 'The master read the report');
            $this->assertTrue(Hilos::$sr->hasQueuedSignals(), 'with the write still in its router');
            $agents->afterStreamedWrites($notify, $origin);
            unset($origin);
            $this->assertNull($originReference->get(), 'A deferred lifecycle notification cannot retain the startup operation');
            $this->assertSame([], $notifications, 'The notification waits behind the real streamed write');

            if (!$askedBeforeReport) {
                $this->master->worker->startHere(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            }
            $this->assertTrue($this->master->worker->isAgentAwaitingStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE),
                'The start waits for the write read before the report');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 3; $pass++) {
                $this->master->worker->advanceStartsAwaitingStopReport();
                $dispatch->invoke($this->master);
                $sourceLink->read();
                $this->deliverToReader();
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, AgentStartDTO::class],
                $this->reader->received, 'The start goes behind the last part of the write read before the report');
            $this->assertSame(2, $agents->getAgentWorkerInfo(RtSyncStreamTransportTestAgent::AGENT_TYPE)?->workerIndex);
            $this->assertSame([null], $notifications, 'The deferred fact cannot borrow the write that freed its barrier');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * @return iterable<string, array{bool, bool}> Whether the worker reported the stop before its link closed, and whether
     *     the start was asked for before the report
     */
    public static function startsHeldOnALinkThatLeaves(): iterable
    {
        yield 'reported, the start asked before the report' => [true, true];
        yield 'reported, the start asked while the write read before the report settles' => [true, false];
        yield 'gone without the report' => [false, true];
    }

    /**
     * An agent stopped on one worker wrote a row too long for one part, and the worker's link closes while that write
     * still waits in the master's router - behind the report of the stop, or with the report never to come: the start
     * held for the report goes to another worker only once the dispatch has handed the write to that worker's stream,
     * as it goes while the link stays, so it reaches the worker behind the write's last part.
     *
     * @param bool $reported Whether the worker reported the stop before its link closed
     * @param bool $askedBeforeReport Whether the start was asked for before the master read the report
     */
    #[DataProvider('startsHeldOnALinkThatLeaves')]
    public function testAStartHeldOnALinkThatLeavesReachesAnotherWorkerOnlyBehindTheLastPartOfTheOldInstancesWrite(
        bool $reported,
        bool $askedBeforeReport,
    ): void {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $agents->addAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, $agent, 1, false);
            $this->master->worker->stopHere(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            if ($askedBeforeReport) {
                $this->master->worker->startHere(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            }
            $this->reader->received = [];

            $this->streamTwoPartWrite($source, $sourceLink);
            if ($reported) {
                $source->send(new WorkerAgentStoppedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            }
            $sourceLink->read();
            $this->drain($sourceLink->rtSyncStream());
            $sourceLink->read();
            $this->assertSame(!$reported, $sourceLink->awaitsStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $this->assertTrue(Hilos::$sr->hasQueuedSignals(), 'The write waits in the master\'s router');
            if (!$askedBeforeReport) {
                $this->master->worker->startHere(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            }

            $closed = $sourceLink->getSocket();
            $this->master->worker->dropClient($sourceLink);
            $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => $socket !== $closed));
            $this->master->worker->advanceStartsAwaitingStopReport();
            $this->assertTrue($this->master->worker->isAgentAwaitingStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE),
                'The start waits for the write read from the link that left');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 3; $pass++) {
                $this->master->worker->advanceStartsAwaitingStopReport();
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, AgentStartDTO::class],
                $this->reader->received, 'The start goes behind the last part of the write read from the link that left');
            for ($pass = 0; $pass < 8; $pass++) {
                $this->master->worker->advanceStartsAwaitingStopReport();
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }
            $this->assertCount(1, array_filter($this->reader->received, static fn (string $frame): bool => $frame === AgentStartDTO::class),
                'The worker is started once: a second start after the first would ask it for the same agent twice');
            $this->assertSame(2, $agents->getAgentWorkerInfo(RtSyncStreamTransportTestAgent::AGENT_TYPE)?->workerIndex);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * @return iterable<string, array{?bool, bool, list<class-string<WorkerDTO>>}> Whether the dispatch applies the write
     *     read from the link that left or refuses it, null with no write read; whether the node starts the agent itself,
     *     as one declared for every node, rather than being asked; and what the reading worker gets, in order
     */
    public static function startsOfAnAgentLostWithItsWorker(): iterable
    {
        yield 'a write waits in the router' => [true, false, [WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, AgentStartDTO::class]];
        yield 'no write waits' => [null, false, [AgentStartDTO::class]];
        yield 'the dispatch refuses the write' => [false, false, [WorkerRtStalenessMessageDTO::class, AgentStartDTO::class]];
        yield 'a per-node agent the node starts itself' => [true, true,
            [WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, AgentStartDTO::class]];
    }

    /**
     * An agent running on one worker wrote a row too long for one part, and the worker's link closes while that write
     * still waits in the master's router, with no stop asked for or reported: the next start of the agent lost with
     * the worker goes to another worker only once the dispatch has handed the write on - applied or refused - so it
     * reaches the worker behind the write's last part, as a start held for a stop report does. A per-node agent, which
     * the node starts again by itself as the link is removed, waits the same way. With no write read from the link the
     * start goes at once.
     *
     * @param ?bool $applied Whether the dispatch applies the write or refuses it, null with no write read
     * @param bool $perNode Whether the node starts the agent itself, as one declared for every node
     * @param list<class-string<WorkerDTO>> $frames What the reading worker gets, in order
     */
    #[DataProvider('startsOfAnAgentLostWithItsWorker')]
    public function testAStartOfAnAgentLostWithItsWorkerReachesAnotherWorkerOnlyBehindTheLastPartOfTheOldInstancesWrite(
        ?bool $applied,
        bool $perNode,
        array $frames,
    ): void {
        $previousAppClass = Hilos::appClass();
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            if ($perNode) {
                new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, RtSyncStreamTransportTestHilos::class);
            }
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $agents->addAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, $agent, 1, false);
            $this->reader->received = [];

            if ($applied !== null) {
                $this->streamTwoPartWrite($source, $sourceLink);
                $sourceLink->read();
                $this->drain($sourceLink->rtSyncStream());
                $sourceLink->read();
                $this->assertTrue($this->routerHolds(SignalTypeConstants::RT_SYNC_CREATED), 'The write waits in the master\'s router');
            }

            $closed = $sourceLink->getSocket();
            $this->master->worker->dropClient($sourceLink);
            $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => $socket !== $closed));
            if (!$perNode) {
                $this->assertFalse($agents->hasAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE), 'The roster lets the agent go with its worker');
                $this->master->worker->startHere(RtSyncStreamTransportTestAgent::AGENT_TYPE);
            }
            $this->assertSame($applied !== null, $this->master->worker->isAgentAwaitingStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE),
                'The start waits for the write read from the link that left, and only for it');
            if ($applied === false) {
                // The dispatch takes the write and answers it refused, as it answers every write it does not apply.
                $refused = Hilos::$sr->getNextQueuedSignal()?->data;
                $this->assertInstanceOf(RtSyncCreatedSignalData::class, $refused);
                RtSyncStreamSettle::settle($refused, false);
            }

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < count($frames); $pass++) {
                $this->master->worker->advanceStartsAwaitingStopReport();
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }

            $this->assertSame($frames, $this->reader->received, 'The start goes behind the last part of the write read from the link that left');
            for ($pass = 0; $pass < 8; $pass++) {
                $this->master->worker->advanceStartsAwaitingStopReport();
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }
            $this->assertCount(1, array_filter($this->reader->received, static fn (string $frame): bool => $frame === AgentStartDTO::class),
                'The worker is started once: a second start after the first would ask it for the same agent twice');
            $this->assertSame(2, $agents->getAgentWorkerInfo(RtSyncStreamTransportTestAgent::AGENT_TYPE)?->workerIndex);
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $previousAppClass);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * @return iterable<string, array{bool, bool}> Whether the agent ran on a worker when it was revoked, and whether that
     *     worker reported the stop before its link closed
     */
    public static function revokedInstances(): iterable
    {
        yield 'the worker reported the stop' => [true, true];
        yield 'the link closed without the report' => [true, false];
        yield 'nothing ran' => [false, false];
    }

    /**
     * An agent revoked on one worker wrote a row too long for one part, and the master read the report of its stop -
     * or saw its link close without it - while that write still waited in its router: the revoke's caller hears that
     * the stopped instance is gone once, and only after the dispatch has handed the write on, so word of the stop
     * never leaves this node ahead of the old instance's last write. With nothing running it hears so at once.
     *
     * @param bool $ran Whether the agent ran on a worker when it was revoked
     * @param bool $reported Whether the worker reported the stop before its link closed
     */
    #[DataProvider('revokedInstances')]
    public function testARevokedInstanceIsGoneOnlyBehindTheWriteItsWorkerStreamedBeforeTheStop(bool $ran, bool $reported): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            // Each time the caller hears the instance is gone: whether the write still waited in the router.
            $toldWithWriteQueued = [];
            $stopped = function () use (&$toldWithWriteQueued): void {
                $toldWithWriteQueued[] = $this->routerHolds(SignalTypeConstants::RT_SYNC_CREATED);
            };
            if (!$ran) {
                $this->master->worker->revokePlacement(RtSyncStreamTransportTestAgent::AGENT_TYPE, null, $stopped);
                $this->assertSame([false], $toldWithWriteQueued, 'Nothing ran, so nothing is left to wait for');

                return;
            }

            [$source, $sourceLink] = $this->link(1);
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $this->master->getAgentManagerDaemon()->addAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, $agent, 1, false);
            $this->master->worker->revokePlacement(RtSyncStreamTransportTestAgent::AGENT_TYPE, null, $stopped);
            $this->assertTrue($sourceLink->awaitsStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $this->assertSame([], $toldWithWriteQueued, 'The stop is sent, and its worker has not reported it');
            $this->reader->received = [];

            $this->streamTwoPartWrite($source, $sourceLink);
            if ($reported) {
                $source->send(new WorkerAgentStoppedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            }
            $sourceLink->read();
            $this->drain($sourceLink->rtSyncStream());
            $sourceLink->read();
            $this->assertSame(!$reported, $sourceLink->awaitsStopReport(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $this->assertTrue(Hilos::$sr->hasQueuedSignals(), 'The write waits in the master\'s router');
            if (!$reported) {
                $closed = $sourceLink->getSocket();
                $this->master->worker->dropClient($sourceLink);
                $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => $socket !== $closed));
            }
            $this->assertSame([], $toldWithWriteQueued, 'The report, or the link\'s departure, came ahead of the write it follows');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && $toldWithWriteQueued === []; $pass++) {
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }
            for ($pass = 0; $pass < 8; $pass++) {
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }

            $this->assertSame([false], $toldWithWriteQueued, 'Told once, after the dispatch handed the write on');
            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class], $this->reader->received,
                'The write reached the other worker');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * Two callers revoked the same agent on its worker, and the first told that the stopped instance is gone raises:
     * the second is told all the same, behind it, and the failure reaches the dispatch that handed the write on.
     */
    public function testACallerTheRevokedInstanceIsGoneToThatRaisesDoesNotKeepTheNextOneUntold(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $failure = new EventLoopException('The first caller failed');
            $told = [];
            [$source, $sourceLink] = $this->link(1);
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $this->master->getAgentManagerDaemon()->addAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, $agent, 1, false);
            $this->master->worker->revokePlacement(RtSyncStreamTransportTestAgent::AGENT_TYPE, null,
                static function () use ($failure, &$told): void {
                    $told[] = 'first';
                    throw $failure;
                });
            $this->master->worker->revokePlacement(RtSyncStreamTransportTestAgent::AGENT_TYPE, null,
                static function () use (&$told): void {
                    $told[] = 'second';
                });
            $this->assertSame([], $told, 'Both wait for the report of the stop sent on the agent\'s connection');
            $this->reader->received = [];

            $this->streamTwoPartWrite($source, $sourceLink);
            $source->send(new WorkerAgentStoppedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE));
            $sourceLink->read();
            $this->drain($sourceLink->rtSyncStream());
            $sourceLink->read();
            $this->assertSame([], $told, 'The report came ahead of the write it follows');

            $raised = null;
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && $told === []; $pass++) {
                try {
                    $dispatch->invoke($this->master);
                } catch (EventLoopException $caught) {
                    $raised = $caught;
                }
                $this->deliverToReader();
            }

            $this->assertSame(['first', 'second'], $told, 'The second caller is told behind the first that raised');
            $this->assertSame($failure, $raised, 'The failure reaches the dispatch that handed the write on');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * Two agents revoked on one worker, each with a caller waiting for its stopped instance to be gone, and the worker's
     * link closes with no report and no write left to hand on: the caller of the first agent raises, the caller of the
     * other agent is told all the same, the node still starts again the per-node agent the close took - the last step of
     * the removal - and the failure reaches whoever dropped the link.
     */
    public function testACallerOfOneAgentRevokedOnALinkThatClosesRaisingDoesNotKeepTheNeighbourOrTheRestOfTheRemovalUndone(): void
    {
        $previousAppClass = Hilos::appClass();
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, RtSyncStreamTransportTestHilos::class);
            $failure = new EventLoopException('The first agent\'s caller failed');
            $told = [];
            [, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            foreach ([RtSyncStreamTransportTestAgent::AGENT_TYPE, self::WRITER] as $agentType) {
                $agent = new RtSyncStreamTransportTestAgent();
                $agent->setWorkerClient($sourceLink);
                $agents->addAgent($agentType, $agent, 1, false);
            }
            $this->master->worker->revokePlacement(RtSyncStreamTransportTestAgent::AGENT_TYPE, null,
                static function () use ($failure, &$told): void {
                    $told[] = 'first agent';
                    throw $failure;
                });
            $this->master->worker->revokePlacement(self::WRITER, null,
                static function () use (&$told): void {
                    $told[] = 'second agent';
                });
            $this->assertSame([], $told, 'Both wait for the report of the stop sent on the agents\' connection');
            $this->reader->received = [];

            $closed = $sourceLink->getSocket();
            $raised = null;
            try {
                $this->master->worker->dropClient($sourceLink);
            } catch (EventLoopException $caught) {
                $raised = $caught;
            }
            $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => $socket !== $closed));

            $this->assertSame(['first agent', 'second agent'], $told, 'The other agent\'s caller is told behind the one that raised, once');
            $this->assertSame($failure, $raised, 'The failure reaches whoever dropped the link');
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 8; $pass++) {
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }
            $this->assertSame([AgentStartDTO::class], $this->reader->received, 'The node started its per-node agent again, once');
            $this->assertSame(2, $agents->getAgentWorkerInfo(RtSyncStreamTransportTestAgent::AGENT_TYPE)?->workerIndex);
        } finally {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $previousAppClass);
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * The agent that alone owns a collection on this node writes a row, and its worker's link closes while the
     * write the master read from that worker still waits in the master's router: the roster lets the agent go at
     * once, and what it owned stays this node's until the dispatch has handed the write on, so the write still
     * goes out to the node that reads the collection, and the claim goes behind it.
     */
    public function testAWriteTheMasterReadFromAWorkerBeforeItsLinkClosedGoesOutToThePeer(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$here, $there, , , $peer] = $this->peerLinks();
            // Node B reads the collection, over an active link of this node's peer server.
            new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($peer, $here);
            new ReflectionProperty(PeerServer::class, 'activeLinks')->setValue($peer, ['node-b' => $here]);
            new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($peer)
                ->note('node-b', SourceChange::KIND_RT, [self::COLLECTION]);
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $writer = new RtSyncStreamTransportTestAgent();
            $writer->setWorkerClient($sourceLink);
            $agents->addAgent(self::WRITER, $writer, 1, false);
            $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(self::WRITER, [self::COLLECTION]));
            $here->write();
            $this->wireDtos($there->getSocket());

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
            $sourceLink->read();
            $this->drain($sourceLink->rtSyncStream());
            $this->assertTrue($this->routerHolds(SignalTypeConstants::RT_SYNC_CREATED), 'The write waits in the master\'s router');

            $closed = $sourceLink->getSocket();
            $this->master->worker->dropClient($sourceLink);
            $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => $socket !== $closed));
            $this->assertFalse($agents->hasAgent(self::WRITER), 'The roster lets the agent go at once');
            $this->assertTrue($agents->rtNodeSourceMap()->owns(self::COLLECTION), 'The claim waits for the write read before the close');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 8; $pass++) {
                $dispatch->invoke($this->master);
                $this->deliverToReader();
                $here->write();
            }

            $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($this->wireDtos($there->getSocket())),
                'The write goes out to node B');
            $this->assertFalse($agents->rtNodeSourceMap()->owns(self::COLLECTION), 'The claim goes behind the write');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A worker's link closes while the master has taken the part of a write from it and not read it through: the
     * write is refused, as any write the master does not apply - the dispatch is handed nothing of it, and the
     * workers that read the row are told it is frozen - so what waits behind the writes a link handed over before
     * its close is exactly those writes.
     */
    public function testAPartTakenAndNotReadThroughWhenALinkClosesIsNotHandedToTheDispatch(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$source, $sourceLink] = $this->link(1);
            $this->reader->received = [];

            $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]));
            $sourceLink->read();
            $this->assertTrue($sourceLink->rtSyncStream()->isReading(), 'The master took the part and has not read it through');

            $closed = $sourceLink->getSocket();
            $this->master->worker->dropClient($sourceLink);
            $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => $socket !== $closed));
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 8; $pass++) {
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }

            $this->assertFalse($sourceLink->rtSyncStream()->isReading(), 'The stream is through with the part');
            $this->assertNotContains(SignalTypeConstants::RT_SYNC_CREATED, $this->master->router->queued,
                'Nothing of the part reaches the dispatch');
            $this->assertSame([WorkerRtStalenessMessageDTO::class], $this->reader->received,
                'The reading worker gets no part of it, only the freeze of the row the refused write leaves');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A thaw waits on the reading worker's link behind a two-part write, and one of its rows freezes again
     * before the write's last part: the freeze goes at once, and the thaw that still waits no longer names
     * that row - written after the freeze, it would undo it on the worker's copy. Its other row thaws
     * behind the write.
     */
    public function testAFreezeGoesAtOnceAndTakesItsRowOutOfAThawWaitingBehindAWrite(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $this->reader->received = [];
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');

            $this->readerLink->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
            $dispatch->invoke($this->master);
            $thaw = new WorkerRtStalenessMessageDTO(self::COLLECTION, ['row-1', 'row-2'], null);
            $this->readerLink->sendRtStaleness($thaw, $thaw->toJson());
            $freeze = new WorkerRtStalenessMessageDTO(self::COLLECTION, ['row-1'], 1700000000.5);
            $this->readerLink->sendRtStaleness($freeze, $freeze->toJson());
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 4; $pass++) {
                $this->deliverToReader();
                $dispatch->invoke($this->master);
            }

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtStalenessMessageDTO::class, WorkerRtSyncStreamDTO::class,
                WorkerRtStalenessMessageDTO::class], $this->reader->received, 'The freeze at once, the thaw behind the write');
            $this->assertSame([[['row-1'], 1700000000.5], [['row-2'], null]], array_map(
                static fn (WorkerRtStalenessMessageDTO $frame): array => [$frame->stateIds, $frame->since],
                $this->reader->staleness,
            ), 'The thaw no longer names the row that froze again');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A link lets go of rows its stream held while the master's effect queue still holds work - the apply of the
     * snapshot that gave them a base again: the master lifts their mark at once and leaves the thaw to the queue,
     * behind that work. A hold of one of them that comes before the thaw's turn freezes it again, here and on the
     * reading worker at once, and the thaw, when its turn comes, no longer names it - written after the freeze, it
     * would leave the worker reading as current a row the master holds frozen.
     */
    public function testAThawQueuedForRowsLetGoOfLeavesOutTheRowHeldAgainBeforeItsTurn(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $hold = new ReflectionProperty(WorkerServer::class, 'rtSyncStreamHold')->getValue($this->master->worker);
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });

            $hold(1, self::COLLECTION, ['row-1', 'row-2'], 1700000000.5);
            $hold(1, self::COLLECTION, ['row-1', 'row-2'], null);
            $this->assertSame([], RtStaleness::staleRows(self::COLLECTION), 'The master lifted its own mark at once');
            $hold(1, self::COLLECTION, ['row-1'], 1700000001.5);
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && count($this->reader->received) < 3; $pass++) {
                $dispatch->invoke($this->master);
                $this->deliverToReader();
            }

            $this->assertSame([[['row-1', 'row-2'], 1700000000.5], [['row-1'], 1700000001.5], [['row-2'], null]], array_map(
                static fn (WorkerRtStalenessMessageDTO $frame): array => [$frame->stateIds, $frame->since],
                $this->reader->staleness,
            ), 'The thaw no longer names the row held again');
            $this->assertSame(1700000001.5, RtStaleness::staleSince(self::COLLECTION, 'row-1'));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /** A peer's operation crosses the peer factory and the master to a reading worker; a stray origin or generation does nothing. */
    public function testPeerOperationCrossesTheMasterToAWorkerAndAStrayOriginIsRefused(): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($this->master);
        $peer = new PeerServer('127.0.0.1', 0, NodeIdentity::of('node-a', 'Node A', NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $peer->setRtSyncStreamWake($this->master->wakeRtSyncStream(...));
        $answers = [];
        $receiving = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$answers): void {
                $answers[] = $frame;
            },
            static function (RtSyncStreamOperation $operation, Closure $settled) use ($peer): void {
                $peer->onRtSyncStreamReceived('node-b', $operation, $settled);
            },
        );
        $wire = [];
        $remote = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$wire): void {
                $wire[] = $frame;
            },
            static function (): void {
            },
            static function (): void {
            },
        );
        $row = ['blob' => str_repeat('peer row ', 4000), 'nested' => ['a' => [1, 2.5, true, null]]];
        $remote->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-2', $row, 'accept-2', emitter: 'emitter-n1'), 'node-b', true);

        $parts = 0;
        while (true) {
            $this->drain($remote);
            $this->assertCount(1, $wire, 'One part is out at a time');
            $parsed = PeerDTO::fromWire(new PeerRtSyncStreamDTO(array_shift($wire))->toJson());
            $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $parsed);
            $receiving->receive($parsed->frame);
            ++$parts;
            if ($parsed->frame->final) {
                break;
            }
            $this->assertSame([RtSyncStreamStatus::Next], array_map(static fn (RtSyncStreamFrame $answer) => $answer->status, $answers));
            $this->assertFalse($this->readerLink->hasPendingWrite(), 'No part reaches the worker before the operation is whole');
            $remote->receive(array_shift($answers));
        }
        $this->assertGreaterThanOrEqual(2, $parts);
        $this->assertSame([RtSyncStreamStatus::Applied], array_map(static fn (RtSyncStreamFrame $answer) => $answer->status, $answers));
        $this->assertTrue($this->readerLink->hasPendingWrite(), 'Applied is answered once the worker delivery is queued');
        $remote->receive(array_shift($answers));
        $this->assertTrue($remote->isIdle());

        $this->deliverToReader();
        $this->assertCount(1, $this->reader->delivered);
        $operation = $this->reader->delivered[0];
        $this->assertSame([
            RtSyncStreamOperation::FIELD_ROW => $row,
            'origin' => 'accept-2',
            RtSyncStreamOperation::FIELD_EMITTER => 'emitter-n1',
            'node' => null,
            'partial' => false,
        ], [
            RtSyncStreamOperation::FIELD_ROW => RtRowValues::nativeMap($operation->row),
            'origin' => $operation->origin,
            RtSyncStreamOperation::FIELD_EMITTER => $operation->emitter,
            'node' => $operation->originNodeId,
            'partial' => $operation->partialOwner,
        ]);
        $this->assertSame('emitter-n1', $operation->signalData()->emitter, 'The worker\'s carrier names the process that sent the fact');

        $remote->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-3', ['blob' => 'third']), 'node-c');
        $this->drain($remote);
        $receiving->receive(PeerDTO::fromWire(new PeerRtSyncStreamDTO(array_shift($wire))->toJson())->frame);
        $this->assertSame([RtSyncStreamStatus::Refused], array_map(static fn (RtSyncStreamFrame $answer) => $answer->status, $answers),
            'An operation naming a node other than the linked one is refused');
        $receiving->receive($this->staleFrame());
        $this->assertCount(1, $answers, 'A part of another generation is not answered');
        $this->assertFalse($this->readerLink->hasPendingWrite(), 'Neither reaches the worker');
    }

    /**
     * A worker's write the master refuses holds its row on the master's end of the link, and the
     * master's copy of the row is frozen for every worker that reads it, since their copies come
     * from that one: a reading worker is told the row froze as of the refusal, the way it is told of
     * every other mark of the master's copy. The writing worker is told nothing - its copy is the
     * one the row is written to. The row's recovery tells the readers it is current again.
     */
    public function testAWorkerWriteTheMasterRefusesFreezesTheRowForTheOtherWorkersThatReadIt(): void
    {
        [$source, $sourceLink] = $this->link(1);
        $source->send(new WorkerSourceInterestDTO([self::COLLECTION], [], 1));
        $sourceLink->read();
        $sourceLink->write();
        $source->read();
        $before = microtime(true);
        $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-4', ['blob' => 'refused']), 'node-x');
        $this->drain($source->stream);
        $sourceLink->read();
        $sourceLink->write();
        $source->read();
        $this->assertSame([RtSyncStreamStatus::Refused], array_map(static fn (RtSyncStreamFrame $answer) => $answer->status,
            $source->answers), 'A worker\'s write naming a node is refused');
        $this->assertSame(['row-4'], $sourceLink->rtSyncStream()->heldRows(self::COLLECTION));

        $this->readerLink->write();
        $this->reader->read();
        $this->assertCount(1, $this->reader->staleness, 'The reading worker is told the row froze');
        $frozen = $this->reader->staleness[0];
        $this->assertSame([self::COLLECTION, ['row-4']], [$frozen->collectionKey, $frozen->stateIds]);
        $this->assertNotNull($frozen->since);
        $this->assertGreaterThanOrEqual($before, $frozen->since);
        $this->assertSame($frozen->since, RtStaleness::staleSince(self::COLLECTION, 'row-4'), 'As of the master\'s own mark');
        $this->assertSame([], $source->staleness, 'The writing worker is told nothing');

        $sourceLink->rtSyncStream()->recover(self::COLLECTION);
        $this->readerLink->write();
        $this->reader->read();
        $this->assertCount(2, $this->reader->staleness, 'The reading worker is told the row thawed');
        $thawed = $this->reader->staleness[1];
        $this->assertSame([self::COLLECTION, ['row-4'], null], [$thawed->collectionKey, $thawed->stateIds, $thawed->since]);
        $this->assertNull(RtStaleness::staleSince(self::COLLECTION, 'row-4'));
    }

    /**
     * A linked node's write the master refuses holds its row on the master's end of the peer link,
     * and the master's copy of the row is frozen for the workers that read it as well: their copies
     * come from that one. None of them wrote the row, so every reader is told. The row's recovery
     * tells them it is current again. The peer server gets the master's mark as the daemon hands it
     * every server it registers.
     */
    public function testANodesWriteTheMasterRefusesFreezesTheRowForTheWorkersThatReadIt(): void
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($this->master);
        $peer = new PeerServer('127.0.0.1', 0, NodeIdentity::of('node-a', 'Node A', NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $this->master->registerServer($peer);
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        array_push($this->sockets, ...$pair);
        $link = new PeerLink($pair[0], $peer, NodeIdentity::of('node-a', 'Node A', NodeRole::Master, []), false,
            new PlainSocketTransport($pair[0]));
        new ReflectionProperty(PeerLink::class, 'remoteIdentity')->setValue($link, NodeIdentity::of('node-b', 'Node B', NodeRole::Master, []));
        $session = $this->openSession($peer, $link, 'node-b');
        $wire = [];
        $remote = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$wire): void {
                $wire[] = $frame;
            },
            static function (): void {
            },
        );

        $before = microtime(true);
        $remote->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-5', ['blob' => 'refused']), 'node-c');
        $link->rtSyncStream()->receive(array_shift($wire));
        $this->assertSame(['row-5'], $link->rtSyncStream()->heldRows(self::COLLECTION), 'A node\'s write naming another node is refused');

        $this->readerLink->write();
        $this->reader->read();
        $this->assertCount(1, $this->reader->staleness, 'The reading worker is told the row froze');
        $frozen = $this->reader->staleness[0];
        $this->assertSame([self::COLLECTION, ['row-5']], [$frozen->collectionKey, $frozen->stateIds]);
        $this->assertNotNull($frozen->since);
        $this->assertGreaterThanOrEqual($before, $frozen->since);
        $this->assertSame($frozen->since, RtStaleness::staleSince(self::COLLECTION, 'row-5'), 'As of the master\'s own mark');

        $session->recoverRtSyncStream(self::COLLECTION);
        $this->readerLink->write();
        $this->reader->read();
        $this->assertCount(2, $this->reader->staleness, 'The reading worker is told the row thawed');
        $thawed = $this->reader->staleness[1];
        $this->assertSame([self::COLLECTION, ['row-5'], null], [$thawed->collectionKey, $thawed->stateIds, $thawed->since]);
        $this->assertNull(RtStaleness::staleSince(self::COLLECTION, 'row-5'));
    }

    /**
     * A node's write too long for one part, and the signal an agent there sends right after it to an
     * agent of this node: the other node writes the signal only behind the write's last part, so the
     * master here publishes the write to the agent's worker before it hands the agent the signal.
     */
    public function testATwoPartWriteOfANodeReachesTheAgentsWorkerBeforeTheSignalSentAfterIt(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$here, $there, , , $peer] = $this->peerLinks();
            $this->reader->received = [];

            $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
            $there->sendFrame($this->signalToReader());
            $this->movePeerFrames($peer, $here, $there, 2);

            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, DaemonAgentMessageDTO::class],
                $this->reader->received, 'The agent\'s worker gets both parts of the write before the signal sent after it');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A node's write too long for one part, and the access re-decision of pages it fans out right after
     * it: the other node writes the re-decision only behind the write's last part, so the master here
     * publishes the write to its reading worker before it hands that worker the re-decision, which
     * reads who is behind a connection from the copy the write updates.
     */
    public function testATwoPartWriteOfANodeReachesTheWorkersBeforeTheAccessReDecisionSentAfterIt(): void
    {
        $loop = new EventLoop();
        try {
            [$local, $remote, [$here, $there]] = $this->replacementServers(browserConnections: true);
            $this->master->registerServer($local);
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            Hilos::$cluster->registerClientSignalSink($this->master);
            $this->reader->received = [];

            $there[0]->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
            $remote->broadcastPageAccessReassess($this->reassessConnection('accept-1'));
            $remote->broadcastConnectionsDelta(['new-tab'], []);
            $early = $this->relayReplacement($there, $here, wire: $wire);
            $this->assertSame([PeerRtSyncStreamDTO::class, PeerTopicChangeDTO::class, PeerTopicChangeDTO::class], $this->frameTypes($early));
            $this->assertSame(PeerTopicName::BrowserConnections, $early[1]->topic);
            $this->assertSame(ConnectionsOrderKind::ReassessConnection, $early[1]->change->putOrders[0]->kind);
            $this->assertSame('accept-1', $early[1]->change->putOrders[0]->acceptKey);
            $this->assertSame(1, PeerSessionWire::afterOf($early[1], json_decode($wire[1], true)));
            $this->assertSame($early[1]->version + 1, $early[2]->version);
            $local->onTick();
            $this->dispatchToReader(1);
            $this->assertSame([], $this->reader->received);
            $this->assertNull(Hilos::$cluster->clientConnections()->announcingNode('new-tab'));

            $this->relayReplacement($here, $there);
            $this->drain($here[0]->rtSyncStream());
            $this->relayReplacement($here, $there);
            $final = $this->relayReplacement($there, $here, scheduledStream: $there[0]->rtSyncStream());
            $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($final));
            $this->dispatchToReader(2);
            $local->onTick();
            $this->dispatchToReader(3);

            $this->assertSame('node-b', Hilos::$cluster->clientConnections()->announcingNode('new-tab'));
            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, WorkerPageAccessReassessConnectionsMessageDTO::class],
                $this->reader->received, 'The reading worker gets both parts of the write before the re-decision sent after it');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    public function testAFreshSessionWaitsForTheRestoredCopyOnTheOriginalReadingIpc(): void
    {
        [$local, $remote, [$oldHere, $oldThere]] = $this->replacementServers(browserConnections: true);
        $this->master->registerServer($local);
        Hilos::$cluster->registerClientSignalSink($this->master);
        $remote->broadcastPageAccessReassess($this->reassessConnection('accept-1'));
        $old = $oldHere[0]->nodeSession();
        $old->session->end(PeerSessionEndReason::Left);
        $oldThere[0]->nodeSession()->session->end(PeerSessionEndReason::Left);

        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $gate = $this->master->rtCopyConfirmation();
        $gate->awaitPeers(true);
        $local->announceSourceInterest(
            PeerSourceInterestFrames::snapshot([$collection], [])->picture,
            static fn (?int $version) => $gate->announce([$collection], [$collection], $version),
            $gate->addressed(...),
        );

        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
        try {
            [$here, $there] = $this->openBrowserPeerSession($local, $remote);
            $new = $here[0]->nodeSession();
            $this->assertNotSame($old->session, $new->session);
            $this->assertSame($old->remoteStart, $new->remoteStart);
            $received = $this->relayReplacement($there, $here, wire: $wire);
            foreach ($received as $offset => $frame) {
                if ($frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof ConnectionsPicture) {
                    $this->assertSame(0, PeerSessionWire::afterOf($frame, json_decode($wire[$offset], true)));
                    $this->assertSame(['accept-1'], array_column($frame->picture->orders, 'acceptKey'));
                    $orderId = $frame->picture->orders[0]->id;
                }
            }
            $this->assertTrue(isset($orderId));

            $this->reader->received = [];
            $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION, $collection], [], 2));
            $this->readerLink->read();
            $this->dispatchToReader(1);
            $this->assertTrue($gate->isAwaited($collection));
            $this->assertSame([], $this->reader->received);
            $this->assertNull(RtSnapshot::row($collection, 'row-1'));

            $outbound = $this->wireLines(PeerTestSession::drainWriter(...$here));
            $interestVersion = null;
            foreach (array_map(PeerDTO::fromWire(...), $outbound) as $frame) {
                if ($frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::SourceInterest) {
                    $interestVersion = $frame->version;
                }
                $this->assertFalse($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange
                    && $frame->change->putApplied !== []);
            }
            $this->assertNotNull($interestVersion);

            $remoteRuntime = new DaemonManagerRtSyncPeerTestRtContext();
            $remoteRuntime->configure();
            $row = ['id' => 'row-1', 'name' => 'restored'];
            Hilos::$rt = $remoteRuntime;
            RtSnapshot::replace($collection, ['row-1' => $row]);
            $stream = $there[0]->rtSyncStream();
            $remote->setRtSyncStreamWake(static function (): void {
            });
            $stream->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-b');
            Hilos::$rt = $runtime;
            $remote->sendSourceInterestAnswered($there[0]->nodeSession(), $interestVersion, []);
            $this->relayReplacement($there, $here, scheduledStream: $stream);
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 128 && count($this->reader->received) < 3; ++$pass) {
                $dispatch->invoke($this->master);
                $local->onTick();
                $this->deliverToReader();
            }
            $this->assertSame($row, RtSnapshot::row($collection, 'row-1'));
            $this->assertSame([['row-1' => $row]], array_slice($this->reader->snapshotRows, 1));
            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, WorkerPageAccessReassessConnectionsMessageDTO::class],
                $this->reader->received);
            $this->master->drain();

            $answered = array_map(PeerDTO::fromWire(...), $this->wireLines(PeerTestSession::drainWriter(...$here)));
            $applied = [];
            foreach ($answered as $frame) {
                if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange) {
                    array_push($applied, ...array_column($frame->change->putApplied, 'id'));
                }
            }
            $this->assertSame([$orderId], $applied);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * The reading worker already holds ROWS when the publisher session ends. The new session of the same
     * start carries the reassessment, and the original IPC stays without it until the restored copy arrives
     * as stream operations. Until that copy arrives, no applied record leaves on the frames the new session
     * wrote to the publisher. The row update precedes the single reassessment, and the publisher gets one
     * applied record of that order.
     */
    public function testAFreshSessionWaitsForTheRestoredCopyWhenTheWorkerAlreadyReadIt(): void
    {
        [$local, $remote, [$oldHere, $oldThere]] = $this->replacementServers(browserConnections: true);
        $this->master->registerServer($local);
        Hilos::$cluster->registerClientSignalSink($this->master);

        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $gate = $this->master->rtCopyConfirmation();
        $gate->awaitPeers(true);
        $local->announceSourceInterest(
            PeerSourceInterestFrames::snapshot([$collection], [])->picture,
            static fn (?int $version) => $gate->announce([$collection], [$collection], $version),
            $gate->addressed(...),
        );
        $oldInterestVersion = null;
        foreach ($this->relayReplacement($oldHere, $oldThere) as $frame) {
            if (($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::SourceInterest) {
                $oldInterestVersion = $frame->version;
            }
        }
        $this->assertNotNull($oldInterestVersion);
        $this->relayReplacement($oldThere, $oldHere);

        $oldRow = ['id' => 'row-1', 'name' => 'old'];
        $this->reader->received = [];
        $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION, $collection], [], 2));
        $this->readerLink->read();
        $this->dispatchToReader(1);
        $this->assertTrue($gate->isAwaited($collection));
        $this->assertNull(RtSnapshot::row($collection, 'row-1'));

        $remoteRuntime = new DaemonManagerRtSyncPeerTestRtContext();
        $remoteRuntime->configure();
        Hilos::$rt = $remoteRuntime;
        RtSnapshot::replace($collection, ['row-1' => $oldRow]);
        $oldStream = $oldThere[0]->rtSyncStream();
        $remote->setRtSyncStreamWake(static function (): void {
        });
        $oldStream->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-b');
        Hilos::$rt = $runtime;
        $remote->sendSourceInterestAnswered($oldThere[0]->nodeSession(), $oldInterestVersion, []);
        $this->relayReplacement($oldThere, $oldHere, scheduledStream: $oldStream);
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
        for ($pass = 0; $pass < 128 && count($this->reader->snapshotRows) < 2; ++$pass) {
            $dispatch->invoke($this->master);
            $local->onTick();
            $this->deliverToReader();
        }
        $this->assertSame($oldRow, RtSnapshot::row($collection, 'row-1'));
        $this->assertSame(['row-1' => $oldRow], $this->reader->snapshotRows[1]);
        $this->assertSame($collection, $this->reader->snapshotHeaders[1][0]);
        $this->assertSame(2, $this->reader->snapshotHeaders[1][1]);
        $this->assertFalse($gate->isAwaited($collection));
        $this->assertSame(2, $this->readerLink->rtReadInterests()[$collection] ?? null);
        $snapshotsBeforeCut = count($this->reader->snapshotRows);

        $remote->broadcastPageAccessReassess($this->reassessConnection('accept-1'));
        $old = $oldHere[0]->nodeSession();
        $old->session->end(PeerSessionEndReason::Left);
        $oldThere[0]->nodeSession()->session->end(PeerSessionEndReason::Left);

        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
        new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
        try {
            [$here, $there] = $this->openBrowserPeerSession($local, $remote);
            $new = $here[0]->nodeSession();
            $this->assertNotSame($old->session, $new->session);
            $this->assertSame($old->remoteStart, $new->remoteStart);
            $received = $this->relayReplacement($there, $here, wire: $wire);
            $orderId = null;
            foreach ($received as $offset => $frame) {
                if ($frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof ConnectionsPicture) {
                    $this->assertSame(0, PeerSessionWire::afterOf($frame, json_decode($wire[$offset], true)));
                    $this->assertSame(['accept-1'], array_column($frame->picture->orders, 'acceptKey'));
                    $this->assertSame(ConnectionsOrderKind::ReassessConnection, $frame->picture->orders[0]->kind);
                    $orderId = $frame->picture->orders[0]->id;
                }
            }
            $this->assertNotNull($orderId);
            $interestVersion = null;
            $sentBeforeRestore = [];
            for ($pass = 0; $pass < 32 && $interestVersion === null; ++$pass) {
                $dispatch->invoke($this->master);
                $local->onTick();
                $announced = $this->relayReplacement($here, $there);
                $sentBeforeRestore = [...$sentBeforeRestore, ...$announced];
                foreach ($announced as $frame) {
                    if (($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                        && $frame->topic === PeerTopicName::SourceInterest) {
                        $interestVersion = $frame->version;
                        $picture = $frame instanceof PeerTopicSnapshotDTO ? $frame->picture : $frame->change->picture;
                        $this->assertContains($collection, $picture->rtCollections);
                    }
                }
                $this->relayReplacement($there, $here);
            }
            $this->assertNotNull($interestVersion);
            $this->assertSame(2, $this->readerLink->rtReadInterests()[$collection] ?? null);

            $this->reader->received = [];
            $this->reader->reassessments = [];
            $this->reader->delivered = [];
            for ($pass = 0; $pass < 128; ++$pass) {
                $dispatch->invoke($this->master);
                $local->onTick();
                $this->deliverToReader();
            }
            $deferred = new ReflectionProperty(PeerServer::class, 'deferredConnectionsOrders')->getValue($local);
            $this->assertTrue(isset($deferred[$new]), 'The new session attempted the reassessment while its copy was missing');
            $heldOrders = [];
            foreach ($deferred[$new] as $order => $_) {
                $heldOrders[] = $order->id;
            }
            $this->assertSame([$orderId], $heldOrders);
            $this->assertSame([], $this->reader->reassessments);
            $this->assertNotContains(WorkerPageAccessReassessConnectionsMessageDTO::class, $this->reader->received);

            $sentBeforeRestore = [...$sentBeforeRestore, ...array_map(PeerDTO::fromWire(...),
                $this->wireLines(PeerTestSession::drainWriter(...$here)))];
            $this->assertNotSame([], $sentBeforeRestore);
            foreach ($sentBeforeRestore as $frame) {
                $this->assertFalse($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange
                    && $frame->change->putApplied !== []);
            }

            $row = ['id' => 'row-1', 'name' => 'restored'];
            Hilos::$rt = $remoteRuntime;
            RtSnapshot::replace($collection, ['row-1' => $row]);
            $stream = $there[0]->rtSyncStream();
            $remote->setRtSyncStreamWake(static function (): void {
            });
            $stream->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-b');
            Hilos::$rt = $runtime;
            $remote->sendSourceInterestAnswered($there[0]->nodeSession(), $interestVersion, []);
            $this->relayReplacement($there, $here, scheduledStream: $stream);
            for ($pass = 0; $pass < 128 && $this->reader->reassessments === []; ++$pass) {
                $dispatch->invoke($this->master);
                $local->onTick();
                $this->deliverToReader();
            }
            $this->assertSame($row, RtSnapshot::row($collection, 'row-1'));
            $this->assertSame($snapshotsBeforeCut, count($this->reader->snapshotRows), 'The standing reader takes the restored row as an operation');
            $restoredOnWorker = null;
            foreach ($this->reader->delivered as $operation) {
                if ($operation->stateId === 'row-1') {
                    $restoredOnWorker = RtRowValues::nativeMap($operation->row);
                }
            }
            $this->assertSame($row, $restoredOnWorker);
            $updateAt = array_search(WorkerRtSyncStreamDTO::class, $this->reader->received, true);
            $reassessAt = array_search(WorkerPageAccessReassessConnectionsMessageDTO::class, $this->reader->received, true);
            $this->assertNotFalse($updateAt);
            $this->assertNotFalse($reassessAt);
            $this->assertLessThan($reassessAt, $updateAt);
            $this->assertCount(1, $this->reader->reassessments);
            $this->assertSame(['accept-1'], $this->reader->reassessments[0]->acceptKeys);
            $this->master->drain();
            for ($pass = 0; $pass < 32; ++$pass) {
                $dispatch->invoke($this->master);
                $local->onTick();
                $this->deliverToReader();
            }
            $this->assertCount(1, $this->reader->reassessments);
            $this->assertSame(1, count(array_keys($this->reader->received, WorkerPageAccessReassessConnectionsMessageDTO::class, true)));

            $answered = array_map(PeerDTO::fromWire(...), $this->wireLines(PeerTestSession::drainWriter(...$here)));
            $applied = [];
            foreach ($answered as $frame) {
                if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange) {
                    foreach ($frame->change->putApplied as $record) {
                        $applied[] = [$record->originNodeId, $record->originStart, $record->id];
                    }
                }
            }
            $this->assertSame([['node-b', $new->remoteStart, $orderId]], $applied);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    private function reassessConnection(string $key): SignalDTO
    {
        return new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
            new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS), new PageAccessReassessConnectionsSignalData([$key]));
    }

    /**
     * A node's two-part RT write and the DB sync it broadcasts right after: the peer DB sync carries
     * the outgoing RT revision in `after`, the receiving node holds it in PeerAfterHold until the marked
     * RT prefix closes, and the reading worker receives both parts of the write before the DB sync.
     */
    public function testATwoPartWriteOfANodeReachesTheWorkersBeforeTheDbSyncSentAfterIt(): void
    {
        $loop = new EventLoop();
        try {
            $this->subscribeReaderToDbCollection();
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$local, $remote, [$here, $there]] = $this->replacementServers();
            $this->master->registerServer($local);
            Hilos::$cluster?->registerDbSyncSink($this->master);
            $this->reader->received = [];

            $there[0]->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
            $remote->broadcastDbSync(SignalTypeConstants::DB_SYNC_CREATED, $this->dbSyncCreatedSignal());
            $bytes = PeerTestSession::drainWriter(...$there);
            $lines = $this->wireLines($bytes);
            $this->assertSame(
                [PeerRtSyncStreamDTO::class, PeerDbSyncDTO::class],
                $this->frameTypes(array_map(PeerDTO::fromWire(...), $lines)),
            );
            $decodedDbSync = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(
                1,
                $decodedDbSync[PeerSessionWire::FIELD_AFTER] ?? null,
                'Peer DB sync carries the current outgoing RT revision in after',
            );
            $this->assertSame(strlen($bytes), socket_write($here[1], $bytes));
            PeerTestSession::readAvailable($here[0]);

            $local->onTick();
            new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget')->invoke($this->master);
            $this->deliverToReader();
            $this->assertSame([], $this->reader->received, 'Peer DB sync waits in after-hold until the RT prefix closes');

            $this->relayReplacement($here, $there);
            $this->drain($here[0]->rtSyncStream());
            $this->relayReplacement($here, $there);
            $final = $this->relayReplacement($there, $here, scheduledStream: $there[0]->rtSyncStream());
            $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($final));
            $this->dispatchToReader(2);
            $local->onTick();
            $this->dispatchToReader(3);

            $this->assertSame(
                [WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, WorkerDbSyncCreatedMessageDTO::class],
                $this->reader->received,
                'The reading worker gets both parts of the write before the DB sync sent after it',
            );
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A node's write in one part and the signal sent after it, read here in one read while the
     * master is busy and has not read the part: the part's arrival queued the master's read of it,
     * the signal is queued for the agent behind that read, and the write the read publishes to the
     * agent's worker is written there ahead of the signal - no hold of the link's parsing is needed.
     */
    public function testAOnePartWriteOfANodeTheMasterHasNotReadStaysAheadOfTheSignalInTheSameRead(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$here, $there, , , $peer] = $this->peerLinks();
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });
            $this->assertLessThan(256, $busy, 'An older effect is still queued');

            $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]), 'node-b');
            $there->sendFrame($this->signalToReader());
            $there->write();
            $here->read();
            $this->assertTrue($here->rtSyncStream()->isReading(), 'The master has not read the part yet');
            $this->movePeerFrames($peer, $here, $there, 1);

            $this->assertSame([WorkerRtSyncStreamDTO::class, DaemonAgentMessageDTO::class], $this->reader->received,
                'The agent\'s worker gets the write before the signal sent after it');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A node's one-part RT write and the peer DB sync sent after it, read here in one read while the
     * master is busy and has not read the part: PeerAfterHold keeps the DB sync until the RT write
     * settles, so the reading worker receives the RT write ahead of the DB sync.
     */
    public function testAOnePartWriteOfANodeTheMasterHasNotReadStaysAheadOfTheDbSyncInTheSameRead(): void
    {
        $loop = new EventLoop();
        try {
            $this->subscribeReaderToDbCollection();
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$here, $there, , , $peer] = $this->peerLinks();
            Hilos::$cluster?->registerDbSyncSink($this->master);
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });
            $this->assertLessThan(256, $busy, 'An older effect is still queued');

            $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]), 'node-b');
            $there->sendFrame($this->dbSyncCreatedFromNodeB());
            $there->write();
            $here->read();
            $this->assertTrue($here->rtSyncStream()->isReading(), 'The master has not read the part yet');
            $peer->onTick();
            $this->assertSame([], $this->reader->received, 'Peer DB sync waits in after-hold until the unread RT write settles');
            $this->movePeerFrames($peer, $here, $there, 1);

            $this->assertSame(
                [WorkerRtSyncStreamDTO::class, WorkerDbSyncCreatedMessageDTO::class],
                $this->reader->received,
                'The reading worker gets the write before the DB sync sent after it',
            );
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    public function testKeepaliveAndHeartbeatDoNotWaitForTheCreditOfAnOpenWrite(): void
    {
        [, $there, $socket] = $this->peerLinks();
        $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $there->sendFrame($this->signalToReader());
        $there->sendFrame(new PeerPingDTO());
        $there->sendFrame(new PeerHeartbeatDTO(1, 'node-b', true));

        $this->assertSame(
            [PeerRtSyncStreamDTO::class, PeerPingDTO::class, PeerHeartbeatDTO::class, PeerSignalDTO::class],
            $this->frameTypes($this->writtenBy($there, $socket)),
        );
        $this->assertTrue($there->rtSyncStream()->isWriting());
    }

    public function testAHostedRemovalTakesAPositionWithAnOpenWrite(): void
    {
        [, $there, $socket, $remote] = $this->peerLinks();
        $order = new PlacementId('node-a', 1, 1);
        $hosted = $this->hostedTopic($remote, $order);
        $remote->startPlacementTopic($there->nodeSession(), PeerTopicName::HostedAgents);
        [$before] = $this->writtenBy($there, $socket);
        $this->assertEquals($order, $before->picture->agents[0]->placementId);

        $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $removal = new HostedAgentRemoval(RtSyncStreamTransportTestAgent::AGENT_TYPE, null, $order);
        $hosted->publish(new HostedAgentsChange($removal), [RtSyncStreamTransportTestAgent::AGENT_TYPE]);

        $early = $this->writtenBy($there, $socket);
        $this->assertSame([PeerRtSyncStreamDTO::class, PeerTopicChangeDTO::class], $this->frameTypes($early));
        $this->assertEquals($removal, $early[1]->change->value);
        $there->rtSyncStream()->receive(RtSyncStreamFrame::ack($there->rtSyncStream()->streamId, 1, 0, RtSyncStreamStatus::Next));

        $after = $this->writtenBy($there, $socket);
        $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($after));
        $this->assertSame([[1, 1, true]], $this->rtPartsAndReceipts([$after[0]], $there->rtSyncStream()));
    }

    public function testAnExactStopOutcomeTakesAPositionWithAnOpenWrite(): void
    {
        [, $there, $socket] = $this->peerLinks();

        $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $stop = new PeerStopAgentDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE, null, 1, 'stop-1', new PlacementId('node-a', 1, 1));
        $outcome = new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: $stop->stoppedStatus());
        $there->sendFrame($outcome);

        $early = $this->writtenBy($there, $socket);
        $this->assertSame([PeerRtSyncStreamDTO::class, PeerRequestOutcomeDTO::class], $this->frameTypes($early));
        $this->assertEquals($outcome, $early[1]);
        $there->rtSyncStream()->receive(RtSyncStreamFrame::ack($there->rtSyncStream()->streamId, 1, 0, RtSyncStreamStatus::Next));

        $after = $this->writtenBy($there, $socket);
        $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($after));
        $this->assertSame([[1, 1, true]], $this->rtPartsAndReceipts([$after[0]], $there->rtSyncStream()));
    }

    #[TestWith([false], 'remote leader awaits the exact reply')]
    #[TestWith([true], 'local leader still holds the reservation')]
    public function testTheFailedStartFollowsTheWriteItsWorkerStreamedBeforeTheReport(bool $localLeader): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$here, $there, , , $peer] = $this->peerLinks();
            $socket = $there->getSocket();
            $mesh = $this->createStub(PlacementMesh::class);
            $mesh->method('nodeCapabilities')->willReturn(['slots=10']);
            $mesh->method('nodePlacementReading')->willReturn(NodePlacementReading::Open);
            $mesh->method('onlineNodeIds')->willReturn(['node-a']);
            $executor = $this->createStub(PlacementExecutor::class);
            $executor->method('placementProfile')->willReturn(ResourceProfile::none());
            $executor->method('executePlacement')->willReturn(null);
            $placement = new ClusterPlacement('node-a', $mesh, $executor);
            Hilos::$cluster->registerPlacement($placement);
            $peer->registerHostedAgentsTopic($placement);
            $topic = $here->nodeSession();
            $peer->startPlacementTopic($topic, PeerTopicName::HostedAgents);
            $agentId = self::WRITER;
            $request = new PeerRequestWire(1, PHP_INT_MAX);
            if ($localLeader) {
                $peer->onTopicSnapshotReceived($here, new PeerTopicSnapshotDTO(
                    PeerTopicName::HostedAgents, 1, new HostedAgentsPicture([], null),
                ));
                $placement->onBecameLeader(1000.0, 7);
                $placement->tick(1000.0);
                $placement->placeAgentOnNode($agentId, null, 'node-a');
                $order = $placement->localPlacementId($agentId);
            } else {
                $this->recognizePlacementLeader($placement, 'node-b', 7);
                $order = new PlacementId('node-b', 7, 1);
                $peer->receiveRequest($topic, $request, fn (PeerRequestReply $reply) =>
                    $placement->onPlaceAgent('node-b', new PeerPlaceAgentDTO($agentId, null, $order), $reply));
            }
            $this->assertInstanceOf(PlacementId::class, $order);
            $this->assertEquals($order, $placement->hostedAgentsPicture()->entriesByOrderKey()[$agentId]->placementId);
            $this->assertSame([PeerTopicSnapshotDTO::class, PeerTopicChangeDTO::class], $this->frameTypes($this->writtenBy($here, $socket)));

            new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($peer, $here);
            new ReflectionProperty(PeerServer::class, 'activeLinks')->setValue($peer, ['node-b' => $here]);
            new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($peer)
                ->note('node-b', SourceChange::KIND_RT, [self::COLLECTION]);
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $agents->addAgent($agentId, $agent, 1, false);
            $sourceLink->sendAgentStart($agentId, placementId: $order);
            $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO($agentId, [self::COLLECTION]));
            $this->writtenBy($here, $socket);

            $this->streamTwoPartWrite($source, $sourceLink);
            $sourceLink->read();
            $this->drain($sourceLink->rtSyncStream());
            $writesHandedOn = false;
            $agents->afterStreamedWrites(static function () use (&$writesHandedOn): void {
                $writesHandedOn = true;
            });
            $this->assertFalse($writesHandedOn);
            $report = new WorkerAgentStartFailedDTO($agentId, $agentId, reason: '');
            $source->send($report);
            $sourceLink->read();
            $this->assertFalse($agents->hasAgent($agentId));
            $this->assertTrue($this->routerHolds(SignalTypeConstants::RT_SYNC_CREATED));
            $this->assertFalse($writesHandedOn);
            $this->assertSame([], $placement->hostedAgentsPicture()->failures());
            $this->assertSame([], $this->writtenBy($here, $socket));
            if ($localLeader) {
                $this->assertSame(PlacementState::Placing, $placement->registry()->get($agentId)?->state);
            }

            $this->reader->received = [];
            $this->dispatchToReader(2);
            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class], $this->reader->received);
            $this->assertTrue($writesHandedOn);
            $stream = $here->rtSyncStream();
            $first = $this->writtenBy($here, $socket);
            $this->assertSame([[1, 0, false]], $this->rtPartsAndReceipts([$first[0]], $stream));
            $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, 0, RtSyncStreamStatus::Next));
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            $dispatch->invoke($this->master);
            $last = $this->writtenBy($here, $socket);
            $this->assertSame([[1, 1, true]], $this->rtPartsAndReceipts(
                array_values(array_filter($last, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO)),
                $stream,
            ));
            $frames = array_values(array_filter([...$first, ...$last], static fn (PeerDTO $frame): bool => !$frame instanceof PeerRtSyncStreamDTO));
            $expected = [PeerTopicChangeDTO::class];
            if (!$localLeader) {
                $expected[] = PeerRequestOutcomeDTO::class;
            }
            $this->assertSame($expected, $this->frameTypes($frames));
            $this->assertInstanceOf(HostedAgentFailure::class, $frames[0]->change->value);
            $this->assertSame($report->reason, $frames[0]->change->value->reason);
            $this->assertEquals($order, $frames[0]->change->value->key->placementId);
            if ($localLeader) {
                $record = $placement->registry()->get($agentId);
                $this->assertSame(PlacementState::Failed, $record?->state);
                $this->assertSame($report->reason, $record->reason);
            } else {
                $status = PeerAgentStatusDTO::failed($agentId, null, $report->reason, placementId: $order, authorityTerm: 7);
                $this->assertEquals(new PeerRequestOutcomeDTO($request->requestId, DeliveryOutcome::Done, reply: $status), $frames[1]);
            }
            $dispatch->invoke($this->master);
            $this->assertSame([], $this->writtenBy($here, $socket));
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }


    public function testAHostedSnapshotAndACommandReplyTakePositionsWhileTheWriteIsOpen(): void
    {
        [, $there, $socket, $remote] = $this->peerLinks();
        $order = new PlacementId('node-a', 1, 1);
        $hosted = $this->hostedTopic($remote, $order);
        $agent = RtSyncStreamTransportTestAgent::AGENT_TYPE;
        $this->assertSame($order, $hosted->snapshot()->picture->entriesByOrderKey()[$agent]->placementId);

        $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $hosted->publish(new HostedAgentsChange(new HostedAgentRemoval($agent, null, $order)), [$agent]);
        $remote->startPlacementTopic($there->nodeSession(), PeerTopicName::HostedAgents);
        $there->sendFrame($this->commandReplyToNodeA());

        $early = $this->writtenBy($there, $socket);
        $this->assertSame([PeerRtSyncStreamDTO::class, PeerTopicSnapshotDTO::class, PeerCommandReplyDTO::class], $this->frameTypes($early));
        $this->assertSame(PeerTopicName::HostedAgents, $early[1]->topic);
        $this->assertArrayNotHasKey($agent, $early[1]->picture->entriesByOrderKey());
        $there->rtSyncStream()->receive(RtSyncStreamFrame::ack($there->rtSyncStream()->streamId, 1, 0, RtSyncStreamStatus::Next));

        $after = $this->writtenBy($there, $socket);
        $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($after));
        $this->assertSame([[1, 1, true]], $this->rtPartsAndReceipts([$after[0]], $there->rtSyncStream()));
    }

    /** @param PlacementId $order Order present on the node before its final write */
    private function hostedTopic(PeerServer $remote, PlacementId $order): PeerPlacementTopic
    {
        $agent = new PeerPlacedAgentEntry(RtSyncStreamTransportTestAgent::AGENT_TYPE, null, $order, PlacementState::Started, workerStarted: true);
        return $remote->registerPlacementTopic(PeerTopicName::HostedAgents, new HostedAgentsPicture([$agent], null), static function (): void {});
    }



    /** A place accepted on a busy master hands the agent to its worker only after the preceding peer write applies. */
    public function testPeerPlacementStartsTheWorkerOnlyAfterTheBusyMasterAppliesThePrecedingWrite(): void
    {
        $loop = new EventLoop();
        $previousAppClass = Hilos::appClass();
        $agentType = RtSyncStreamTransportTestAgent::AGENT_TYPE;
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $row = ['id' => 'row-1', 'name' => 'from the leader'];
        $clusterSettings = [
            'CLUSTER_ENABLED' => 'true',
            'CLUSTER_NODE_ID' => 'node-b',
            'CLUSTER_NODE_NAME' => 'Node B',
            'CLUSTER_NODE_ROLE' => 'master',
            'CLUSTER_NODE_CAPABILITIES' => 'slots=10',
        ];
        $previousSettings = [];
        $busy = true;
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $leader = $this->replacementServer('node-a');
            $follower = $this->replacementServer('node-b');
            $this->master->registerServer($follower);
            [$there, $here] = $this->replacementPair($leader, $follower, false);

            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, RtSyncStreamTransportPlacementHilos::class);
            foreach ($clusterSettings as $key => $value) {
                $previousSettings[$key] = getenv($key);
                putenv($key . '=' . $value);
            }
            $runtime = new DaemonManagerRtSyncPeerTestRtContext();
            $runtime->configure();
            Hilos::$rt = $runtime;
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerRtSyncSink($this->master);
            $placement = $this->mountPeerPlacement($follower, 'node-b');
            $this->recognizePlacementLeader($placement, 'node-a', 7);
            $this->assertTrue($placement->acceptsLeaderCommand('node-a', 7));

            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                while ($busy) {
                    yield;
                }
            });
            $outgoing = $there[0]->rtSyncStream();
            $incoming = $here[0]->rtSyncStream();
            $outgoing->send(new RtSyncCreatedSignalData($collection, 'row-1', $row), 'node-a');
            $this->relayReplacement($there, $here, scheduledStream: $outgoing);
            $this->assertTrue($incoming->isReading(), 'The peer read queued its RT pump on the master');

            $order = new PlacementId('node-a', 7, 1);
            $before = $here[0]->nodeSession()->session->receivedThrough();
            $leader->request('node-b', new PeerPlaceAgentDTO($agentType, null, $order), static function (): void {
            });
            $this->relayReplacement($there, $here);
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            $dispatch->invoke($this->master);
            $follower->onTick();
            $this->deliverToReader();
            $this->assertSame($before + 1, $here[0]->nodeSession()->session->receivedThrough());
            $this->assertSame(0, $incoming->incomingCompletedThrough());
            $this->assertNull(RtSnapshot::row($collection, 'row-1'));
            $this->assertSame([], $this->reader->started, 'The worker has its socket but the master still owes the write');

            $busy = false;
            for ($pass = 0; $pass < 64 && $this->reader->started === []; ++$pass) {
                $dispatch->invoke($this->master);
                $follower->onTick();
                $this->deliverToReader();
            }
            $this->assertSame([$agentType], $this->reader->started);
            $this->assertSame($row, RtSnapshot::row($collection, 'row-1'), 'The row is published at the first worker start');
            $this->assertSame(1, $incoming->incomingCompletedThrough());
            $this->assertEquals($order, $placement->localPlacementId($agentType));
            $this->relayReplacement($here, $there);
            $this->relayReplacement($there, $here);
            $dispatch->invoke($this->master);
            $follower->onTick();
            $this->deliverToReader();
            $this->assertSame([$agentType], $this->reader->started);
        } finally {
            $busy = false;
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $previousAppClass);
            foreach ($previousSettings as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            $loop->close();
        }
    }

    /**
     * A node's write too long for one part confirms a row this node's copy holds frozen: the master lifts
     * its own mark, and tells the worker that reads the row only behind the write's last part, so the
     * worker never reads the row as current ahead of the write.
     */
    public function testAThawReachesTheReadingWorkerOnlyBehindTheLastPartOfTheWriteThatGaveIt(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$here, $there, , , $peer] = $this->peerLinks();
            RtStaleness::mark(self::COLLECTION, ['row-1'], microtime(true));
            $this->reader->received = [];

            $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
                ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
            $this->movePeerFrames($peer, $here, $there, 2);

            $this->assertNull(RtStaleness::staleSince(self::COLLECTION, 'row-1'), 'The master lifted its own mark');
            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, WorkerRtStalenessMessageDTO::class],
                $this->reader->received, 'The reading worker gets both parts of the write before the thaw');
            $this->assertSame([self::COLLECTION, ['row-1'], null],
                [$this->reader->staleness[0]->collectionKey, $this->reader->staleness[0]->stateIds, $this->reader->staleness[0]->since]);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A command's reply a node forwards behind its write, read here in one read while the master is busy
     * and has not read the write's part: the reply waits in the master's effect queue behind that read,
     * as a signal to an agent does, so the page that asked for the command - here an agent's restart - is
     * answered only behind the write.
     */
    public function testAForwardedCommandReplyIsHandledHereOnlyBehindTheReadOfTheWriteSentBeforeIt(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$here, $there, , , $peer] = $this->peerLinks();
            Hilos::$cluster?->registerClientSignalSink($this->master);
            $restarts = new ReflectionProperty(DaemonManager::class, 'pageAgentRestarts')->getValue($this->master);
            $this->assertInstanceOf(PageAgentRestarts::class, $restarts);
            new ReflectionProperty(PageAgentRestarts::class, 'waiters')->setValue($restarts, ['cid-1' => new PageAgentRestartWaiter(
                new DaemonAgentRestartRequestSignalData(RtSyncStreamTransportTestAgent::AGENT_TYPE, 'node-a', 'accept-1', null,
                    RtSyncStreamTransportTestAgent::AGENT_TYPE, null), INF)]);
            $this->reader->received = [];
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; $busy++) {
                    yield;
                }
            });

            $there->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]), 'node-b');
            $before = $here->nodeSession()->session->receivedThrough();
            $there->sendFrame($this->commandReplyToNodeA());
            $there->write();
            $here->read();
            $there->write();
            $here->read();

            $this->assertTrue($here->rtSyncStream()->isReading(), 'The master has not read the part yet');
            $this->assertSame($before + 1, $here->nodeSession()->session->receivedThrough());
            $this->assertTrue($restarts->hasWaiter('cid-1'), 'The reply waits behind the read of the part');

            $this->movePeerFrames($peer, $here, $there, 1);

            $this->assertFalse($restarts->hasWaiter('cid-1'), 'The reply is handled');
            $this->assertSame([WorkerRtSyncStreamDTO::class, DaemonAgentMessageDTO::class], $this->reader->received,
                'The page\'s agent gets the write before the answer to its restart');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * The confirmed resume goes on with a queued or partially emitted write on the new socket, in
     * the same stream: the part the old socket already carried is written again as it was cut, behind the decision,
     * and the write continues behind it without beginning again. The receiving master and reading worker apply
     * its original data once, before the next write.
     *
     * @param bool $partial Whether the old transport already emitted the first part
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplacementDeliversQueuedAndPartialWritesOnTheNewSocket(bool $partial): void
    {
        [$a, $b, $old] = $this->replacementServers();
        if (!$partial) {
            $b->setRtSyncStreamWake(static function (): void {
            });
        }
        $stream = $old[1][0]->rtSyncStream();
        $row = ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)];
        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', $row), 'node-b');
        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-2', ['owner' => null]), 'node-b');
        $oldParts = $this->relayReplacement($old[1], $old[0]);
        $this->assertCount($partial ? 1 : 0, $oldParts);
        if ($partial) {
            $this->assertFalse($oldParts[0]->frame->final);
            $this->assertSame($stream->streamId, $oldParts[0]->frame->streamId);
        }
        $new = $this->replacementPair($a, $b, true, $oldParts, $partial
            ? [$this->answerOf($stream, 1, 0, RtSyncStreamStatus::Next)]
            : []);
        $this->assertSame($stream, $new[1][0]->rtSyncStream(), 'The stream is the session\'s: the replacement opened no other');
        $old[1][0]->close();
        $old[0][0]->close();
        $this->assertSame([], $this->reader->applied, 'The old partial write was never applied');
        $history = [];
        for ($pass = 0; $pass < 32 && count($this->reader->applied) < 2; ++$pass) {
            $this->drain($stream);
            array_push($history, ...$this->relayReplacement($new[1], $new[0]));
            $this->drain($new[0][0]->rtSyncStream());
            $this->master->drain();
            $this->deliverToReader();
            $this->relayReplacement($new[0], $new[1]);
        }
        $this->assertSame(['write row-1', 'write row-2'], $this->reader->applied);
        $this->assertSame($row, RtRowValues::nativeMap($this->reader->delivered[0]->row));
        $this->assertSame(
            $partial ? [[1, 1, true], [2, 0, true]] : [[1, 0, false], [1, 1, true], [2, 0, true]],
            $this->rtPartsAndReceipts($history, $stream),
            'The write goes on behind the part replayed after resume: it does not begin again',
        );
    }

    /**
     * A wholly sent old final W0 - still on its socket, or accepted and partway through decode - applies on the
     * master's own FIFO before W1, taken before the replacement, its waiting signal F1 and the new W2, once each.
     * W0 is not answered yet, so the new link carries it again ahead of the rest; the replaced link parses nothing
     * more, and the repeat of what it brought is not applied a second time. The worker sees exactly [W0, W1, F1, W2] when W2 arrives after F1 was
     * handled; with W2 in the same read, F1 still follows W1.
     *
     * @param bool $accepted Whether the old final is accepted and partway through decode
     * @param bool $late Whether W2 is sent only once F1 was parsed and handled
     */
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    public function testAWhollySentOldFinalAppliesOnceBeforeTheWritesAndFramesBehindIt(bool $accepted, bool $late): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$a, $b, $old] = $this->replacementServers();
            $this->reader->received = [];
            $a->setRtSyncStreamWake($this->master->wakeRtSyncStream(...));
            $b->setRtSyncStreamWake(static function (): void {
            });
            $stream = $old[1][0]->rtSyncStream();
            $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['value' => 0]), 'node-b');
            $final = $this->wholeFinal($old[1]);
            $this->assertSame(strlen(self::wire($final)), socket_write($old[0][1], self::wire($final)));
            if ($accepted) {
                $old[0][0]->read();
                $this->assertTrue($old[0][0]->rtSyncStream()->pump(new RtWorkBudget(4, 4096)));
                $this->assertTrue($old[0][0]->rtSyncStream()->isReading(), 'The old decode still needs another portion');
            }
            $stream->send(new RtSyncUpdatedSignalData(self::COLLECTION, 'row-1', ['value' => 1], previous: ['value' => 0]), 'node-b');
            $signal = $this->packSignalBeforeCut($old[1][0]);
            $new = $this->replacementPair($a, $b, true, [$final, $signal]);
            $later = new RtSyncUpdatedSignalData(self::COLLECTION, 'row-1', ['value' => 2], previous: ['value' => 1]);
            if (!$late) {
                $stream->send($later, 'node-b');
            }
            $this->assertSame(
                $late ? [PeerRtSyncStreamDTO::class] : [PeerRtSyncStreamDTO::class, PeerRtSyncStreamDTO::class],
                $this->frameTypes($this->relayReplacement($new[1], $new[0], scheduledStream: $stream)),
                'The remaining write parts follow the replayed W0 and waiting signal',
            );
            $this->dispatchToReader(2);
            $a->onTick();
            $this->dispatchToReader($late ? 3 : 4);
            if ($late) {
                $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, DaemonAgentMessageDTO::class],
                    $this->reader->received, 'F1 was parsed and handled after W1');
                $stream->send($later, 'node-b');
                $this->relayReplacement($new[1], $new[0], scheduledStream: $stream);
                $this->dispatchToReader(4);
            }
            $this->assertSame([0, 1, 2], $this->deliveredValues(), 'W0, W1 and W2 apply in the order sent, once each');
            $this->assertSame(['row-1', 'row-1', 'row-1'], array_column($this->reader->delivered, 'stateId'));
            $this->assertCount(4, $this->reader->received, 'Nothing reaches the worker twice: the repeat of W0 is answered, not applied');
            $this->assertGreaterThanOrEqual(2, array_search(DaemonAgentMessageDTO::class, $this->reader->received, true),
                'F1 never reaches the worker before W1');
            if ($late) {
                $this->assertSame([
                    WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class,
                    DaemonAgentMessageDTO::class, WorkerRtSyncStreamDTO::class,
                ], $this->reader->received, 'The worker gets W0, W1, F1, W2, as on one connection');
            }
            $this->dispatchToReader(4);
            $this->relayReplacement($new[0], $new[1]);
            $this->assertTrue($stream->isIdle(), 'Every write is answered on the new link, W0 for both of its copies');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * An old final already queued for daemon apply keeps its existing source FIFO position after replacement: its
     * copy written again on the new link finds it accepted and not applied, and is neither applied nor answered
     * ahead of it.
     */
    public function testAnOldFinalAlreadyQueuedForDaemonApplyKeepsItsFifoAfterReplacement(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            [$a, $b, $old] = $this->replacementServers();
            $a->setRtSyncStreamWake($this->master->wakeRtSyncStream(...));
            $b->setRtSyncStreamWake(static function (): void {
            });
            $busy = 0;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                for (; $busy < 256; ++$busy) {
                    yield;
                }
            });
            $stream = $old[1][0]->rtSyncStream();
            $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['value' => 0]), 'node-b');
            $this->drain($stream);
            [$final] = $this->relayReplacement($old[1], $old[0]);
            $oldIncoming = $old[0][0]->rtSyncStream();
            $this->assertTrue($oldIncoming->isReading());
            $this->assertTrue($oldIncoming->pump(new RtWorkBudget(4, 4096)), 'Decode consumes portions before apply');
            $this->assertTrue($oldIncoming->isReading());
            $this->drain($oldIncoming);
            $this->assertFalse($oldIncoming->isReading(), 'The host returned null, with its apply still queued');
            $this->assertLessThan(256, $busy);
            $this->assertSame([], $this->reader->delivered);

            $stream->send(new RtSyncUpdatedSignalData(self::COLLECTION, 'row-1', ['value' => 1], previous: ['value' => 0]), 'node-b');
            $new = $this->replacementPair($a, $b, true, [$final]);
            $stream->send(new RtSyncUpdatedSignalData(self::COLLECTION, 'row-1', ['value' => 2], previous: ['value' => 1]), 'node-b');
            $this->relayReplacement($new[1], $new[0], scheduledStream: $stream);
            $this->relayReplacement($old[1], $old[0]);
            $new[0][0]->read();
            $this->relayReplacement($old[0], $old[1]);
            $new[1][0]->read();
            $this->drain($new[0][0]->rtSyncStream());
            $this->assertSame([], $this->reader->delivered);
            $oldReference = WeakReference::create($old[0][0]);
            new ReflectionMethod(AbstractServer::class, 'dropClient')->invoke($a, $old[0][0]);
            unset($old[0], $oldIncoming);
            gc_collect_cycles();
            $this->assertNull($oldReference->get(), 'The session and the work of its stream survive the old socket, and do not hold it');

            for ($pass = 0; $pass < 128 && count($this->reader->delivered) < 3; ++$pass) {
                new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget')->invoke($this->master);
                $this->deliverToReader();
            }
            $this->assertSame([0, 1, 2], array_map(
                static fn (RtSyncStreamOperation $operation): int => RtRowValues::nativeMap($operation->row)['value'],
                $this->reader->delivered,
            ));
            $this->relayReplacement($new[0], $new[1]);
            $this->assertTrue($stream->isIdle(), 'Every write is answered on the new link, the old final once it applied');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    public function testTheExactAnswerOnTheNewSocketWaitsForPublicationBeforeTheFirstWorkerSnapshot(): void
    {
        [$a, $b, $old] = $this->replacementServers();
        $held = $old[0][0]->nodeSession();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $confirmation = $this->master->getAgentManagerDaemon()->rtCopyConfirmation();
        $confirmation->awaitPeers(true);
        $a->announceSourceInterest(
            PeerSourceInterestFrames::snapshot([$collection], [])->picture,
            static fn (?int $version) => $confirmation->announce([$collection], [$collection], $version),
            $confirmation->addressed(...),
        );
        $this->relayReplacement($old[0], $old[1]);
        $this->relayReplacement($old[1], $old[0]);
        $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION, $collection], [], 2));
        $this->readerLink->read();
        $this->assertTrue($confirmation->isAwaited($collection));
        $this->assertFalse($this->readerLink->hasPendingWrite());

        $remoteRuntime = new DaemonManagerRtSyncPeerTestRtContext();
        $remoteRuntime->configure();
        $row = ['id' => 'row-1', 'name' => 'Ada'];
        Hilos::$rt = $remoteRuntime;
        RtSnapshot::replace($collection, ['row-1' => $row]);
        $stream = $old[1][0]->rtSyncStream();
        $b->setRtSyncStreamWake(static function (): void {
        });
        $stream->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-b');
        Hilos::$rt = $runtime;
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $a->setRtSyncStreamWake($this->master->wakeRtSyncStream(...));
            $busy = true;
            SignalDispatcherFixture::queue($this->master, static function () use (&$busy): Generator {
                while ($busy) {
                    yield;
                }
            });
            $this->drain($stream);
            [$final] = $this->relayReplacement($old[1], $old[0]);
            $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $final);
            $this->assertTrue($final->frame->final);
            $this->assertTrue($old[0][0]->rtSyncStream()->isReading());
            $this->assertNull(RtSnapshot::row($collection, 'row-1'));

            $new = $this->replacementPair($a, $b, true, [$final]);
            $this->assertSame($held, $new[0][0]->nodeSession());
            $b->sendSourceInterestAnswered($new[1][0]->nodeSession(), 2, []);
            $beforeAnswer = $held->session->receivedThrough();
            $frames = $this->relayReplacement($new[1], $new[0]);
            $this->assertContainsEquals(PeerSourceInterestAnsweredDTO::forVersion('node-b', 2, []), $frames);
            $this->assertSame($beforeAnswer + 1, $held->session->receivedThrough());
            $this->assertTrue($confirmation->isAwaited($collection));
            $this->assertNull(RtSnapshot::row($collection, 'row-1'));
            $this->assertFalse($this->readerLink->hasPendingWrite());
            $this->assertSame([], $this->reader->applied);

            $busy = false;
            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 128; ++$pass) {
                $dispatch->invoke($this->master);
                $a->onTick();
                if ($this->readerLink->hasPendingWrite()) {
                    $this->assertSame($row, RtSnapshot::row($collection, 'row-1'), 'The row is published before the worker takes its snapshot');
                    $this->deliverToReader();
                }
            }
            $this->assertSame($row, RtSnapshot::row($collection, 'row-1'));
            $this->assertSame(['write row-1', 'snapshot ' . $collection], $this->reader->applied);
            $this->assertSame([['row-1' => $row]], array_slice($this->reader->snapshotRows, 1));
            $this->assertFalse($confirmation->isAwaited($collection));
            $this->relayReplacement($new[0], $new[1]);
            $this->assertTrue($stream->isIdle());
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * A replacement ends no wait for answers. A write sent whole whose answer was lost with the old link is
     * written again on the new one; the receiver, which applied it, gives the same closing answer again as soon as
     * the new link reads it, and that ends its wait. A wait that also covers a write cut on the old link holds until that write is answered on the
     * new one, and a write taken later extends neither.
     */
    public function testReplacementEndsNoWaitAndTheAnswerGivenAgainEndsTheWaitOfAWriteSentWhole(): void
    {
        [$a, $b, $old] = $this->replacementServers();
        $session = $old[1][0]->nodeSession();
        $stream = $session->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'sent', ['value' => 0]), 'node-b');
        [$sent] = $this->relayReplacement($old[1], $old[0]);
        $this->master->drain();
        $this->deliverToReader();
        $old[0][0]->write();
        $oldAnswers = $this->wireDtos($old[0][1]);
        $this->assertCount(1, $oldAnswers, 'The answer leaves on the old link and is lost on its way');
        $this->assertSame(RtSyncStreamStatus::Applied, $oldAnswers[0]->frame->status);
        $told = [];
        $session->afterRtWritesAnswered(static function () use (&$told): void {
            $told[] = 'sent only';
        });
        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'cut',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $oldParts = $this->relayReplacement($old[1], $old[0]);
        $this->assertCount(1, $oldParts);
        $this->assertFalse($oldParts[0]->frame->final);
        $session->afterRtWritesAnswered(static function () use (&$told): void {
            $told[] = 'mixed';
        });
        // Each frame written again is answered again, the write applied before the replacement with the same closing answer.
        $new = $this->replacementPair($a, $b, true, [$sent, $oldParts[0]], [
            $oldAnswers[0],
            $this->answerOf($stream, 2, 0, RtSyncStreamStatus::Next),
        ]);
        $this->assertSame(['sent only'], $told, 'The answer given again ends the wait of the write sent whole, and no other');
        $old[1][0]->close();
        $old[0][0]->close();
        $new[0][0]->read();
        $new[1][0]->read();
        $this->assertSame(['sent only'], $told, 'The close of the old link ends no wait');

        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'later', ['value' => 3]), 'node-b');
        $this->drain($stream);
        $tail = $this->relayReplacement($new[1], $new[0]);
        $this->assertSame([[2, 1, true], [3, 0, true]], $this->rtPartsAndReceipts($tail, $stream),
            'The cut write goes on with its final part, and the later write follows');
        $this->drain($new[0][0]->rtSyncStream());
        $this->master->drain();
        $this->deliverToReader();
        $this->assertSame(['write sent', 'write cut', 'write later'], $this->reader->applied,
            'The write sent whole is applied once, though written twice');
        $answers = $this->writtenBy(...$new[0]);
        $this->assertSame([2, 3], array_map(static fn (PeerRtSyncStreamDTO $answer): int => $answer->frame->sequence, $answers));
        $this->assertSame(['sent only'], $told, 'Sending and applying still leave the answer of the cut write outstanding');
        $this->assertSame(strlen(self::wire($answers[0])), socket_write($new[1][1], self::wire($answers[0])));
        $new[1][0]->read();
        $this->assertSame(['sent only', 'mixed'], $told);
        $this->assertFalse($stream->isIdle(), 'The later write has its own unanswered obligation');
        $this->assertSame(strlen(self::wire($answers[1])), socket_write($new[1][1], self::wire($answers[1])));
        $new[1][0]->read();
        $this->assertTrue($stream->isIdle());
    }

    /**
     * Two confirmed replacements carry a partial write on in one stream: each new link is handed the part not
     * answered yet again, as it was cut, and the write never begins again. Neither replacement ends its waits: the
     * answer the third link brings ends them, once, and the replaced links are collected.
     */
    public function testRepeatedReplacementCarriesAPartialWriteAndItsWaitsPastCollectedReplacedLinks(): void
    {
        [$a, $b, $old] = $this->replacementServers();
        $b->setRtSyncStreamWake(static function (): void {
        });
        $session = $old[1][0]->nodeSession();
        $stream = $session->rtSyncStream();
        $row = ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)];
        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', $row), 'node-b');
        $told = 0;
        $session->afterRtWritesAnswered(static function () use (&$told): void {
            ++$told;
        });
        $this->drain($stream);
        $old[1][0]->write();
        [$firstPart] = $this->wireDtos($old[1][1]);
        $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $firstPart);
        $this->assertFalse($firstPart->frame->final);
        $signal = $this->packSignalBeforeCut($old[1][0]);
        $middle = $this->replacementPair($a, $b, true, [$firstPart, $signal],
            [$this->answerOf($stream, 1, 0, RtSyncStreamStatus::Next)]);
        $this->drain($stream);
        $lost = $this->writtenBy(...$middle[1]);
        $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($lost));
        $this->assertSame([$firstPart->frame->streamId, 1, 1, true],
            [$lost[0]->frame->streamId, $lost[0]->frame->sequence, $lost[0]->frame->part, $lost[0]->frame->final]);
        $late = 0;
        $session->afterRtWritesAnswered(static function () use (&$late): void {
            ++$late;
        });
        $this->assertSame([0, 0], [$told, $late], 'The replacement ends no wait');
        // The third link carries the write on from its second part, in the stream the first one opened, and the
        // frame behind it; the peer answers the write as soon as it reads that part.
        $latest = $this->replacementPair($a, $b, true, [$lost[0]],
            [$this->answerOf($stream, 1, 1, RtSyncStreamStatus::Applied)]);
        $this->assertSame([1, 1], [$told, $late], 'The answer ends both waits, once');
        $firstWeak = WeakReference::create($old[1][0]);
        $secondWeak = WeakReference::create($middle[1][0]);
        $b->dropClient($old[1][0]);
        $b->dropClient($middle[1][0]);
        $this->assertNotContains($old[1][0], $b->getClients());
        $this->assertNotContains($middle[1][0], $b->getClients());
        $this->assertSame([1, 1], [$told, $late], 'Closing both replaced links tells no wait again');
        unset($old[1], $middle[1]);
        gc_collect_cycles();
        $this->assertNull($firstWeak->get());
        $this->assertNull($secondWeak->get());
        $this->drain($latest[0][0]->rtSyncStream());
        $this->master->drain();
        $a->onTick();
        $this->master->drain();
        $this->deliverToReader();
        $this->assertSame(['write row-1'], $this->reader->applied);
        $this->assertSame($row, RtRowValues::nativeMap($this->reader->delivered[0]->row));
        $this->assertSame([1, 1], [$told, $late]);
    }

    /**
     * A cut of the session's current link ends no wait for answers: the session stands and waits for its next
     * link. The end of the session ends each wait once, even after its earlier links were collected, and lets go
     * of what the waits held. It tells them on the server's next pass, not on the stack of whoever ended the
     * session, and what one raises is reported there instead of reaching that caller.
     *
     * @param bool $raises Whether the first completion raises a non-exception Throwable
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheEndOfTheSessionEndsItsWaitsOnceAndReleasesTheirStronglyHeldCallbacks(bool $raises): void
    {
        [$a, $b, $old] = $this->replacementServers();
        $b->setRtSyncStreamWake(static function (): void {
        });
        $reported = [];
        $this->reportContainedFailuresTo($b, $reported);
        $session = $old[1][0]->nodeSession();
        $session->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $signal = $this->packSignalBeforeCut($old[1][0]);
        $told = [];
        $failure = new Error('The closing callback failed');
        $session->afterRtWritesAnswered(static function () use (&$told, $raises, $failure): void {
            $told[] = 'first';
            if ($raises) {
                throw $failure;
            }
        });
        $obligation = static function () use (&$told): void {
            $told[] = 'owned';
        };
        $held = WeakReference::create($obligation);
        $session->afterRtWritesAnswered(static function () use ($obligation): void {
            $obligation();
        });
        unset($obligation);
        $middle = $this->replacementPair($a, $b, true, [$signal]);
        $latest = $this->replacementPair($a, $b, true);
        $session->afterRtWritesAnswered(static function () use (&$told): void {
            $told[] = 'late';
        });
        $firstWeak = WeakReference::create($old[1][0]);
        $secondWeak = WeakReference::create($middle[1][0]);
        $b->dropClient($old[1][0]);
        $b->dropClient($middle[1][0]);
        $this->assertNotContains($old[1][0], $b->getClients());
        $this->assertNotContains($middle[1][0], $b->getClients());
        unset($old[1], $middle[1]);
        gc_collect_cycles();
        $this->assertNull($firstWeak->get());
        $this->assertNull($secondWeak->get());
        $this->assertNotNull($held->get(), 'The session holds the callback obligation independently of the collected links');
        $this->assertSame([], $told);

        $b->dropClient($latest[1][0]);
        $this->assertNotContains($latest[1][0], $b->getClients());
        $this->assertSame([], $told, 'The cut of the current link ends no wait: the session stands and waits for its next link');
        $this->assertNotNull($b->sessionClaimFor('node-a'));

        $session->session->end(PeerSessionEndReason::Silence);
        $this->assertNull($b->sessionClaimFor('node-a'), 'The session is gone from the server');
        $this->assertSame([], $told, 'The end tells no wait on the stack of whoever ended the session');
        $b->onTick();
        $this->assertSame(['first', 'owned', 'late'], $told, 'The waits end on the next pass, past the one that raised');
        $this->assertSame($raises ? [$failure] : [], $reported, 'A callback failure is reported, and reaches nobody who ended the session');
        $this->assertNull($held->get(), 'Completing the obligation releases its strong capture');
        $session->session->end(PeerSessionEndReason::Silence);
        $session->afterRtWritesAnswered(static function () use (&$told): void {
            $told[] = 'ended';
        });
        $b->afterRtWritesAnswered(static function () use (&$told): void {
            $told[] = 'server';
        });
        $this->assertSame(['first', 'owned', 'late', 'ended', 'server'], $told);
        $currentWeak = WeakReference::create($latest[1][0]);
        unset($latest[1]);
        gc_collect_cycles();
        $this->assertNull($currentWeak->get(), 'Neither the ended session nor a frame that waited in it retains the closed socket');
        $this->assertSame([], $this->reader->applied, 'The end of a session cannot turn an unfinished write into delivery');
    }

    /**
     * A node waiting for its RT writes to be answered by every node it holds a session with - here three, one of
     * whose answers is held - is told only once the held one answered too, and once.
     */
    public function testAWaitForRtAnswersEndsOnlyOnceTheLastOfThreeSessionsAnswered(): void
    {
        [$remote, $links] = $this->threePeerLinks();
        $answered = 0;
        $remote->afterRtWritesAnswered(static function () use (&$answered): void {
            ++$answered;
        });

        $this->assertSame(0, $answered, 'Every session carries a write not answered yet');
        $this->answerRtWrite($links['node-a']);
        $this->answerRtWrite($links['node-c']);
        $this->assertSame(0, $answered, 'The held session has not answered yet');

        $this->answerRtWrite($links['node-d']);
        $this->assertSame(1, $answered, 'The last session answered, and the wait is told once');
    }

    /**
     * A link that closes takes no obligation with it: its session stands, the answer may still come on the
     * session's next link, and the wait holds. The end of the session brings no more answers, and ends the wait
     * on the server's next pass.
     */
    public function testAClosedLinkHoldsTheWaitForItsRtAnswersUntilItsSessionEnds(): void
    {
        [$remote, $links] = $this->threePeerLinks();
        $answered = 0;
        $remote->afterRtWritesAnswered(static function () use (&$answered): void {
            ++$answered;
        });
        $this->answerRtWrite($links['node-a']);
        $this->answerRtWrite($links['node-c']);
        $session = $links['node-d']->nodeSession();

        $links['node-d']->close();
        $this->assertSame(0, $answered, 'The closed link ends no wait: its session still waits for the answer');
        $this->assertNull($session->link());

        $session->session->end(PeerSessionEndReason::Silence);
        $this->assertSame(0, $answered, 'The end tells no wait on the stack of whoever ended the session');
        $remote->onTick();
        $this->assertSame(1, $answered, 'The ended session no longer holds the wait');
    }

    /**
     * A wait of an ended session raises - the fact behind it failed: the session has left the server and its
     * link is dropped by then, the session's other waits are told all the same, and the failure is reported as a
     * contained failure instead of reaching the one who ended the session.
     */
    public function testAWaitThatRaisesAsItsSessionEndsLeavesTheSessionGoneFromTheServer(): void
    {
        [$remote, $links] = $this->threePeerLinks();
        $reported = [];
        $this->reportContainedFailuresTo($remote, $reported);
        $failure = new EventLoopException('The fact behind the wait failed');
        $told = [];
        $session = $links['node-d']->nodeSession();
        $session->afterRtWritesAnswered(static function () use ($failure, &$told): void {
            $told[] = 'raises';
            throw $failure;
        });
        $remote->afterRtWritesAnswered(static function () use (&$told): void {
            $told[] = 'every session';
        });
        $this->answerRtWrite($links['node-a']);
        $this->answerRtWrite($links['node-c']);

        $session->session->end(PeerSessionEndReason::Silence);
        $this->assertSame([], $told, 'The end tells no wait on the stack of whoever ended the session');
        $this->assertNull($remote->sessionClaimFor('node-d'), 'The session is gone from the server');
        $this->assertTrue($links['node-d']->shouldClose(), 'and its link is dropped with it');
        $remote->onTick();
        $this->assertSame(['raises', 'every session'], $told, 'The ended session\'s other wait is told all the same');
        $this->assertSame([$failure], $reported, 'The failure of the wait is not silenced: the server reports it');

        $remote->afterRtWritesAnswered(static function () use (&$told): void {
            $told[] = 'after the end';
        });
        $this->assertSame(['raises', 'every session', 'after the end'], $told,
            'A later wait does not hold on the ended session\'s write never answered');
    }

    /**
     * The aggregate wait and the real placement stopped consumer wait through a replacement for the answer to a
     * write taken before it, which comes on the new link - and not for W2, taken after them.
     */
    public function testReplacementKeepsTheAggregateAndStopOutcomeBehindTheAnswerOnTheNewLink(): void
    {
        $b = $this->replacementServer('node-b');
        [$links] = $this->linksWithAWrite($b, ['node-c' => 'Node C', 'node-d' => 'Node D']);
        $a = $this->replacementServer('node-a');
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($this->master);
        $b->setRtSyncStreamWake(static function (): void {
        });
        $old = $this->replacementPair($a, $b, false);
        $executor = $this->createStub(PlacementExecutor::class);
        $completion = null;
        $executor->method('revokePlacement')->willReturnCallback(static function (
            string $agentType, ?string $index, Closure $stopped,
        ) use (&$completion): void {
            $completion = $stopped;
        });
        $placement = new ClusterPlacement('node-b', $b, $executor);
        $this->recognizePlacementLeader($placement, 'node-a', 7);
        $session = $old[1][0]->nodeSession();
        $stream = $session->rtSyncStream();
        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]), 'node-b');
        $answered = 0;
        $b->afterRtWritesAnswered(static function () use (&$answered): void {
            ++$answered;
        });
        $agentType = RtSyncStreamTransportTestAgent::AGENT_TYPE;
        $order = new PlacementId('node-a', 7, 1);
        new ReflectionProperty(ClusterPlacement::class, 'hosted')->setValue($placement, [
            $agentType => new PlacementRecord($agentType, null, 'node-b', PlacementState::Started, placementId: $order),
        ]);
        $stop = new PeerStopAgentDTO($agentType, null, 7, 'stop-1', $order);
        $request = new PeerRequestWire(1, PHP_INT_MAX);
        $b->receiveRequest($session, $request, fn (PeerRequestReply $reply) => $placement->onStopAgent('node-a', $stop, $reply));
        $this->assertInstanceOf(Closure::class, $completion);
        $completion();
        $this->answerRtWrite($links['node-c']);
        $this->answerRtWrite($links['node-d']);
        $new = $this->replacementPair($a, $b, true, [], []);
        $late = 0;
        $session->afterRtWritesAnswered(static function () use (&$late): void {
            ++$late;
        });
        $old[1][0]->close();
        $old[0][0]->close();
        $new[0][0]->read();
        $new[1][0]->read();
        $this->assertSame([0, 0], [$answered, $late], 'Neither the replacement nor the close of the old link ends a wait');
        $this->assertSame($new[1][0], new ReflectionProperty(PeerServer::class, 'activeLinks')->getValue($b)['node-a']);
        $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-2', ['owner' => null]), 'node-b');
        $this->assertSame([PeerRtSyncStreamDTO::class, PeerRtSyncStreamDTO::class],
            $this->frameTypes($this->relayReplacement($new[1], $new[0], scheduledStream: $stream)), 'Stopped is still held');
        $this->drain($new[0][0]->rtSyncStream());
        $this->master->drain();
        $answers = $this->writtenBy(...$new[0]);
        $this->assertCount(2, $answers);
        $this->assertSame([1, 2], [$answers[0]->frame->sequence, $answers[1]->frame->sequence]);
        $this->assertSame(strlen(self::wire($answers[0])), socket_write($new[1][1], self::wire($answers[0])));
        $new[1][0]->read();
        $this->assertSame([1, 1], [$answered, $late], 'The later unacknowledged write does not extend the earlier waits');
        $stopped = new PeerRequestOutcomeDTO($request->requestId, DeliveryOutcome::Done, reply: $stop->stoppedStatus());
        $this->assertEquals([$stopped], $this->writtenBy(...$new[1]));
    }

    /**
     * A managed stop tells the leader that the instance is gone only once the peer applied the instance's last
     * write - also when the link to that peer is replaced right behind the write. The report waits on the session
     * with the peer, and neither the replacement nor the close of the replaced link ends that wait. The write, not
     * answered, is written again on the new link, and the report follows its answer whatever became of the first
     * copy: the peer applied it and the answer was lost with the old link, so the copy is answered again as soon as
     * the new link reads it; the peer
     * accepted it and had not applied it, so the copy brings nothing and the one answer comes once the write
     * applied; the peer never read it, so the copy on the new link is the first it reads.
     *
     * @param string $fate What became of the write on the old link: `applied`, `queued` or `unread`
     */
    #[TestWith(['applied'])]
    #[TestWith(['queued'])]
    #[TestWith(['unread'])]
    public function testAManagedStopTellsTheLeaderOnlyBehindTheAnswerToItsLastWriteAcrossAReplacement(string $fate): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            $b = $this->replacementServer('node-b');
            [$links, $farEnds] = $this->linksWithAWrite($b, ['node-c' => 'Node C']);
            $this->answerRtWrite($links['node-c']);
            $a = $this->replacementServer('node-a');
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerRtSyncSink($this->master);
            $a->setRtSyncStreamWake($this->master->wakeRtSyncStream(...));
            $b->setRtSyncStreamWake(static function (): void {
            });
            $old = $this->replacementPair($a, $b, false);
            $this->reader->received = [];
            $placement = new ClusterPlacement('node-b', $b, $this->master->worker);
            $this->recognizePlacementLeader($placement, 'node-c', 7);
            $this->assertTrue($placement->acceptsLeaderCommand('node-c', 7));
            $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($this->writtenBy($links['node-c'], $farEnds['node-c'])));

            $agentType = RtSyncStreamTransportTestAgent::AGENT_TYPE;
            $order = new PlacementId('node-c', 7, 1);
            [$source, $sourceLink] = $this->link(1);
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $this->master->getAgentManagerDaemon()->addAgent($agentType, $agent, 1, false);
            new ReflectionProperty(ClusterPlacement::class, 'hosted')->setValue($placement, [
                $agentType => new PlacementRecord($agentType, null, 'node-b', PlacementState::Started, placementId: $order),
            ]);
            $stop = new PeerStopAgentDTO($agentType, null, 7, 'stop-1', $order);
            $request = new PeerRequestWire(1, PHP_INT_MAX);
            $b->receiveRequest($links['node-c']->nodeSession(), $request,
                fn (PeerRequestReply $reply) => $placement->onStopAgent('node-c', $stop, $reply));
            $this->assertTrue($sourceLink->awaitsStopReport($agentType), 'The stop is sent to the worker hosting the instance');

            $stream = $old[1][0]->rtSyncStream();
            $stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'last', ['owner' => null]), 'node-b');
            if ($fate === 'unread') {
                $write = $this->wholeFinal($old[1]);
            } else {
                $this->drain($stream);
                [$write] = $this->relayReplacement($old[1], $old[0]);
                $this->drain($old[0][0]->rtSyncStream());
                $this->assertFalse($old[0][0]->rtSyncStream()->isReading(), 'The peer accepted the write: its apply is queued');
            }
            $lost = [];
            if ($fate === 'applied') {
                $this->dispatchToReader(1);
                $old[0][0]->write();
                $lost = $this->wireDtos($old[0][1]);
                $this->assertCount(1, $lost, 'The answer leaves on the old link and is lost on its way');
                $this->assertSame(RtSyncStreamStatus::Applied, $lost[0]->frame->status);
            }
            $this->assertSame($fate === 'applied' ? ['write last'] : [], $this->reader->applied);

            $source->send(new WorkerAgentStoppedDTO($agentType));
            $sourceLink->read();
            $this->assertFalse($sourceLink->awaitsStopReport($agentType), 'The instance is gone');
            $this->assertSame([], $this->writtenBy($links['node-c'], $farEnds['node-c']),
                'The last write of the instance is not answered: the leader hears nothing');

            // Only a write the peer applied is answered when its copy arrives, and as it was answered.
            $new = $this->replacementPair($a, $b, true, [$write], $lost);
            $heard = $this->writtenBy($links['node-c'], $farEnds['node-c']);
            $old[1][0]->close();
            $old[0][0]->close();
            $new[0][0]->read();
            $new[1][0]->read();
            $this->assertSame([], $this->writtenBy($links['node-c'], $farEnds['node-c']), 'The close of the replaced link ends no wait');
            if ($fate !== 'applied') {
                $this->assertSame([], $heard, 'nor does the replacement');
                $this->drain($new[0][0]->rtSyncStream());
                $this->relayReplacement($new[0], $new[1], []);
                $this->assertSame([], $this->reader->applied);
                $this->assertSame([], $this->writtenBy($links['node-c'], $farEnds['node-c']),
                    'The peer has not applied the write: the leader hears nothing');
                $this->dispatchToReader(1);
                $this->relayReplacement($new[0], $new[1]);
                $heard = $this->writtenBy($links['node-c'], $farEnds['node-c']);
            }
            $this->assertSame(['write last'], $this->reader->applied, 'The peer applied the write once, whichever link brought it');
            $this->assertCount(1, $this->reader->received, 'and its copy did not reach the worker');
            $this->assertCount(1, $heard, 'The leader hears of the stop once, behind the answer to the write');
            $expected = new PeerRequestOutcomeDTO($request->requestId, DeliveryOutcome::Done, reply: $stop->stoppedStatus());
            $this->assertSame($expected->toJson(), $heard[0]->toJson());
            $this->assertTrue($stream->isIdle());
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    public function testAnImportedStopHandsTheLiveWorkerToTheReplacingOrderBeforeItCanStart(): void
    {
        $loop = new EventLoop();
        $previousAppClass = Hilos::appClass();
        $clusterSettings = [
            'CLUSTER_ENABLED' => 'true',
            'CLUSTER_NODE_ID' => 'node-b',
            'CLUSTER_NODE_NAME' => 'Node B',
            'CLUSTER_NODE_ROLE' => 'master',
            'CLUSTER_NODE_CAPABILITIES' => 'slots=10',
        ];
        $previousSettings = [];
        try {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, RtSyncStreamTransportPlacementHilos::class);
            foreach ($clusterSettings as $key => $value) {
                $previousSettings[$key] = getenv($key);
                putenv($key . '=' . $value);
            }
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerRtSyncSink($this->master);
            Hilos::$cluster->registry()->recordPeer(NodeIdentity::of('node-c', 'Node C', NodeRole::Master, []), 1000.0);
            $peer = $this->replacementServer('node-b');
            [$links, $farEnds] = $this->linksWithAWrite($peer, ['node-c' => 'Node C']);
            $leaderLink = $links['node-c'];
            $leaderSocket = $farEnds['node-c'];
            $placement = new ClusterPlacement('node-b', $peer, $this->master->worker);
            Hilos::$cluster->registerPlacement($placement);
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);

            $agentType = RtSyncStreamTransportTestAgent::AGENT_TYPE;
            [$source, $sourceLink] = $this->link(1);
            $agents = $this->master->getAgentManagerDaemon();
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $agents->addAgent($agentType, $agent, 1, false);
            $agents->handleAgentStarted(new WorkerAgentStartedDTO($agentType, $agentType));
            // The neighboring instance makes this worker the busier one after the stop.
            $neighbor = new RtSyncStreamTransportTestAgent();
            $neighbor->setWorkerClient($sourceLink);
            $agents->addAgent('stream_neighbour', $neighbor, 1, false);
            $old = new PlacementId('node-c', 7, 1);
            $record = new PlacementRecord($agentType, null, 'node-b', PlacementState::Started, placementId: $old, workerStarted: true);
            new ReflectionProperty(ClusterPlacement::class, 'hosted')->setValue($placement, [$agentType => $record]);
            new ReflectionProperty(ClusterPlacement::class, 'hostedFacts')->setValue($placement, [$agentType => new HostedAgentFact($record)]);
            $peer->registerHostedAgentsTopic($placement, rejoinStops: true);
            $placement->onBecameLeader(1000.0, 8);
            $snapshot = new PlacementSnapshot('node-c', 7, 10, [
                new PlacementRecord($agentType, null, 'node-b', PlacementState::Stopped, placementId: $old),
            ]);
            $peer->onTopicSnapshotReceived($leaderLink, new PeerTopicSnapshotDTO(
                PeerTopicName::HostedAgents, 1, new HostedAgentsPicture([], $snapshot),
            ));
            $this->assertSame([PeerRtSyncStreamDTO::class], $this->frameTypes($this->writtenBy($leaderLink, $leaderSocket)));

            $next = new PlacementId('node-c', 9, 1);
            $request = new PeerRequestWire(1, PHP_INT_MAX);
            $placement->setHoldWake(function (?string $id) use (
                $placement, $peer, $leaderLink, $agents, $agent, $agentType, $old, $next, $request, $sourceLink,
            ): void {
                if ($id !== $agentType || $placement->registry()->get($id)?->state !== PlacementState::Stopped) {
                    return;
                }
                new ReflectionProperty(ClusterPlacement::class, 'placementRecoveries')->setValue($placement, [$id => new PlacementRecovery($old)]);
                $placement->setHoldWake(function (?string $id) use (
                    $placement, $peer, $leaderLink, $agents, $agent, $agentType, $next, $request, $sourceLink,
                ): void {
                    if ($id !== $agentType) {
                        return;
                    }
                    $placement->setHoldWake(null);
                    $this->assertSame($agent, $agents->getAgent($agentType));
                    $this->assertSame($sourceLink, $agent->getWorkerClient());
                    $this->assertFalse($sourceLink->awaitsStopReport($agentType));
                    $placement->onLostLeadership();
                    $this->recognizePlacementLeader($placement, 'node-c', $next->term);
                    $peer->receiveRequest($leaderLink->nodeSession(), $request, fn (PeerRequestReply $reply) =>
                        $placement->onPlaceAgent('node-c', new PeerPlaceAgentDTO($agentType, null, $next), $reply));
                });
            });
            $this->reader->received = [];
            $placement->tick(1000.0);
            $sourceLink->write();
            $source->read();
            $this->assertSame([$agentType], $source->stopped);
            $this->assertSame([], $this->reader->stopped);
            $this->assertTrue($sourceLink->awaitsStopReport($agentType));
            $this->assertTrue($this->master->worker->isAgentAwaitingStopReport($agentType));
            $this->assertTrue($placement->isLocalPlacementCurrent($agentType, $next));
            $peer->startPlacementTopic($leaderLink->nodeSession(), PeerTopicName::HostedAgents);
            // The outcome of the Place queues behind the picture, and the loop is what moves that queue.
            $leaderLink->nodeSession()->bindPlacementTopics($loop);
            $loop->tick();
            $this->assertSame([], $this->writtenBy($leaderLink, $leaderSocket), 'The old worker cannot answer the new Place');

            $this->streamTwoPartWrite($source, $sourceLink);
            $source->send(new WorkerAgentStoppedDTO($agentType));
            $sourceLink->read();
            $this->drain($sourceLink->rtSyncStream());
            $sourceLink->read();
            $this->assertFalse($sourceLink->awaitsStopReport($agentType));
            $this->assertTrue($placement->isLocalPlacementCurrent($agentType, $next));
            $this->assertTrue(Hilos::$sr->hasQueuedSignals());
            $this->master->worker->advanceStartsAwaitingStopReport();
            $this->deliverToReader();
            $this->assertSame([], $this->reader->received, 'The replacement waits for the streamed write before it starts');

            $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
            for ($pass = 0; $pass < 64 && !in_array(AgentStartDTO::class, $this->reader->received, true); $pass++) {
                $dispatch->invoke($this->master);
                $this->master->worker->advanceStartsAwaitingStopReport();
                $sourceLink->read();
                $this->deliverToReader();
            }
            $this->assertFalse($this->master->worker->isAgentAwaitingStopReport($agentType), 'Local dispatch released the Worker wait');
            $this->assertFalse($this->master->worker->isAgentAwaitingWorker($agentType));
            $this->assertTrue($placement->isLocalPlacementCurrent($agentType, $next));
            $this->assertNotNull($agents->getAgent($agentType), 'The current replacement obtained a roster entry');
            $this->assertNotSame($agent, $agents->getAgent($agentType));
            $this->assertSame($this->readerLink, $agents->getAgent($agentType)->getWorkerClient());
            $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, AgentStartDTO::class], $this->reader->received);
            $this->assertTrue($placement->hasPendingLocalStop($agentType), 'The peer still owes an RT answer for the Stop');
            $loop->tick();
            $this->assertSame([], $this->writtenBy($leaderLink, $leaderSocket), 'Until that answer the leader hears nothing');

            $this->reader->send(new WorkerAgentStartedDTO($agentType, $agentType));
            $this->readerLink->read();
            $this->assertSame($next, $placement->localPlacementId($agentType));
            $this->assertTrue($placement->hasPendingLocalStop($agentType));
            $placement->tick(1000.0);
            $loop->tick();
            $this->assertSame([], $this->writtenBy($leaderLink, $leaderSocket), 'nor does the start of the replacement reach it');
            $this->answerRtWrite($leaderLink);
            $this->assertFalse($placement->hasPendingLocalStop($agentType));
            $placement->tick(1000.0);
            $loop->tick();
            $frames = $this->writtenBy($leaderLink, $leaderSocket);
            $this->assertSame([PeerTopicSnapshotDTO::class, PeerRequestOutcomeDTO::class], $this->frameTypes($frames),
                'Behind the answer the picture leaves first and the outcome of the Place follows it');
            $firstPicture = $frames[0];
            $this->assertSame(PeerTopicName::HostedAgents, $firstPicture->topic);
            $this->assertCount(1, $firstPicture->picture->agents);
            $this->assertEquals($next, $firstPicture->picture->agents[0]->placementId);
            $this->assertTrue($firstPicture->picture->agents[0]->workerStarted, 'The first picture already carries the start');
            $outcomes = array_values(array_filter($frames,
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRequestOutcomeDTO));
            $this->assertCount(1, $outcomes);
            $this->assertEquals(new PeerRequestOutcomeDTO(
                $request->requestId, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started($agentType, null, 2, $next, 9, workerStarted: true),
            ), $outcomes[0]);
            $sourceLink->write();
            $source->read();
            $this->assertSame([$agentType], $source->stopped);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $previousAppClass);
            foreach ($previousSettings as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    /** A membership claim survives writer replacement and orders the refusal and the dependent Stop. */
    public function testLeadershipChangeReplaysOnItsSuccessorBeforeTheRefusalAndStop(): void
    {
        $loop = new EventLoop();
        try {
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($this->master, $loop);
            new ReflectionMethod(DaemonManager::class, 'attachSignalDispatchEventLoop')->invoke($this->master);
            Hilos::$cluster = new ClusterContext();
            Hilos::$cluster->registerRtSyncSink($this->master);
            $leader = $this->replacementServer('node-a');
            $follower = $this->replacementServer('node-b');
            $old = $this->replacementPair($leader, $follower, false);
            $placement = new ClusterPlacement('node-b', $follower, $this->master->worker);
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($follower, $placement);
            $follower->registerHostedAgentsTopic($placement, rejoinStops: true);
            $follower->startPlacementTopic($old[1][0]->nodeSession(), PeerTopicName::HostedAgents);
            $this->relayReplacement($old[1], $old[0]);
            $leadership = new MembershipLeadership();
            Hilos::$cluster->registerLeadership($leadership);
            new ReflectionProperty(PeerServer::class, 'membershipLeadership')->setValue($follower, $leadership);
            $leader->publishLeadership(7, true);
            $this->relayReplacement($old[0], $old[1]);
            $this->relayReplacement($old[1], $old[0]);
            $this->assertTrue($placement->acceptsLeaderCommand('node-a', 7), 'The follower answers to the old term');

            $agentType = RtSyncStreamTransportTestAgent::AGENT_TYPE;
            $order = new PlacementId('node-a', 7, 1);
            [, $sourceLink] = $this->link(1);
            $agent = new RtSyncStreamTransportTestAgent();
            $agent->setWorkerClient($sourceLink);
            $this->master->getAgentManagerDaemon()->addAgent($agentType, $agent, 1, false);
            new ReflectionProperty(ClusterPlacement::class, 'hosted')->setValue($placement, [
                $agentType => new PlacementRecord($agentType, null, 'node-b', PlacementState::Started, placementId: $order),
            ]);

            $leaderSession = $old[0][0]->nodeSession()->session;
            $earlier = $leaderSession->counters()->sent;
            $leader->publishLeadership(8, true);
            $membership = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($leader);
            $claim = new PeerTopicChangeDTO(PeerTopicName::Membership, $membership->publisher->snapshot()->version,
                new MembershipChange(new MembershipLeadershipClaim(8, true)));
            $this->assertSame($earlier + 1, $leaderSession->counters()->sent);
            $this->assertFalse($placement->acceptsLeaderCommand('node-a', 8));
            $position = $leaderSession->counters()->sent;
            $new = $this->replacementPair($leader, $follower, true, dialerReplay: [
                PeerSessionEnvelope::numbered($position, $leaderSession->receivedThrough(), $claim->toJson()),
            ]);
            $this->assertTrue($old[0][0]->isReplaced());
            $this->assertSame([], $this->writtenBy($old[0][0], $old[0][1]), 'The replaced link closes with the claim unsent');
            $old[0][0]->close();
            $old[1][0]->close();
            $this->assertTrue($placement->acceptsLeaderCommand('node-a', 8));
            $this->assertSame($position, $new[0][0]->nodeSession()->session->counters()->acknowledged);

            Hilos::$cluster->registerRtClaimSink($this->master);
            $refusal = static fn (int $term): RtClaimRefusal => new RtClaimRefusal(
                self::COLLECTION, [], $agentType, null, $agentType, 'node-a', self::WRITER, $term);
            $leader->publishLeadership(7, true);
            $leader->publishRtClaimRefusals('node-b', [$refusal(7)]);
            $this->relayReplacement($new[0], $new[1]);
            $this->assertTrue($this->master->worker->allowsPlacementRecovery($agentType, null),
                'A late refusal of the old term is still turned away');
            $this->assertFalse($sourceLink->awaitsStopReport($agentType));

            $leader->publishLeadership(8, true);
            $sendStop = $leader->rtClaimRefusalStopRoute('node-b');
            $leader->publishRtClaimRefusals('node-b', [$refusal(8)]);
            $stop = new PeerStopAgentDTO($agentType, null, 8, 'stop-8', $order);
            $admitted = false;
            $sendStop($stop, static function (): void {}, static function () use (&$admitted): void {
                $admitted = true;
            }, static fn (): bool => true);
            $this->assertTrue($admitted);
            $frames = $this->relayReplacement($new[0], $new[1]);
            $this->assertEquals([
                new PeerTopicChangeDTO(PeerTopicName::RtClaimRefusals, 4, new RtClaimRefusalsChange([$refusal(8)])),
                $stop,
            ], array_slice($frames, -2), 'The current refusal is read before the dependent Stop');
            $this->assertFalse($this->master->worker->allowsPlacementRecovery($agentType, null),
                'The follower takes the refusal of the new term');
            $this->assertTrue($sourceLink->awaitsStopReport($agentType), 'and the stop of the new term takes the conflicting instance down');
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachSignalDispatchEventLoop')->invoke($this->master);
            $loop->close();
        }
    }

    /**
     * @param PeerServer $server Peer server whose contained failures the case reads
     * @param list<Throwable> $reported Filled with each failure the server reports as contained, in order
     */
    private function reportContainedFailuresTo(PeerServer $server, array &$reported): void
    {
        $sink = $this->createStub(ContainedFailureSink::class);
        $sink->method('reportContainedFailure')->willReturnCallback(static function (ContainedFailure $report) use (&$reported): void {
            $reported[] = $report->failure;
        });
        $server->setContainedFailureSink($sink);
    }

    /** @param string $leader Node whose membership claim reached this test's host */
    private function recognizePlacementLeader(ClusterPlacement $host, string $leader, int $term): void
    {
        $leadership = Hilos::$cluster->leadership();
        if (!$leadership instanceof MembershipLeadership) {
            $leadership = new MembershipLeadership();
            Hilos::$cluster->registerLeadership($leadership);
        }
        $leadership->refresh([$leader => new MembershipLeadershipClaim($term, true)]);
        $host->enableHostedStopRejoin();
        $host->recognizeHostedPlacementLeader($leader, $term);
    }

    /**
     * @param ?AgentRestartDoor $door Local master entry point for peer restarts
     * @param bool $browserConnections Whether both endpoints publish browser connection pictures
     * @return array{PeerServer, PeerServer, array{array{PeerLink, Socket}, array{PeerLink, Socket}}} Real initial handshake
     */
    private function replacementServers(?AgentRestartDoor $door = null, bool $browserConnections = false): array
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($this->master);
        Hilos::$cluster->registerAgentSignalSink($this->master);
        $a = $this->replacementServer('node-a', $door);
        $b = $this->replacementServer('node-b');
        $this->hostOnReader();
        if ($browserConnections) {
            Hilos::$cluster->registerClientConnections(new ClusterClientLocation('node-a'));
            [$here, $there] = $this->openBrowserPeerSession($a, $b);
            $this->relayReplacement($there, $here);
            $this->relayReplacement($here, $there);
            return [$a, $b, [$here, $there]];
        }

        return [$a, $b, $this->replacementPair($a, $b, false)];
    }

    /**
     * @param PeerServer $local Receiver of the browser order
     * @param PeerServer $remote Publisher dialing the link
     * @return array{array{PeerLink, Socket}, array{PeerLink, Socket}} Endpoints before the publisher sends its snapshots
     */
    private function openBrowserPeerSession(PeerServer $local, PeerServer $remote): array
    {
        $here = $this->replacementEndpoint($local, 'node-a', 'node-b', false);
        $there = $this->replacementEndpoint($remote, 'node-b', 'node-a', true);
        $there[0]->startHandshake();
        $this->assertInstanceOf(PeerHelloDTO::class, $this->relayReplacement($there, $here)[0]);
        $welcome = $this->relayReplacement($here, $there)[0];
        $this->assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        $this->assertTrue($welcome->keepNew);
        return [$here, $there];
    }

    /**
     * @param string $nodeId Certified identity
     * @param ?AgentRestartDoor $door Master entry point for peer restarts
     * @return PeerServer Real owner, without timers or another process
     */
    private function replacementServer(string $nodeId, ?AgentRestartDoor $door = null): PeerServer
    {
        return new PeerServer('127.0.0.1', 0, NodeIdentity::of($nodeId, $nodeId, NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared(), ...PeerTestVoting::startupFor($nodeId), agentRestartDoor: $door);
    }

    /**
     * @param PeerServer $a First owner
     * @param PeerServer $b Second owner
     * @param bool $replacement Whether A dials the preferred replacement
     * @param list<PeerDTO|PeerSessionEnvelope> $acceptorReplay Replay in its original order, including unanswered RT parts
     * @param list<PeerRtSyncStreamDTO> $dialerAnswers Answers to the acceptor's replay
     * @param list<PeerSessionEnvelope> $dialerReplay Numbered frames that can switch the acceptor before its replay
     * @return array{array{PeerLink, Socket}, array{PeerLink, Socket}} Endpoints with relay sockets
     */
    private function replacementPair(
        PeerServer $a,
        PeerServer $b,
        bool $replacement,
        array $acceptorReplay = [],
        array $dialerAnswers = [],
        array $dialerReplay = [],
    ): array {
        $first = $this->replacementEndpoint($a, 'node-a', 'node-b', $replacement);
        $second = $this->replacementEndpoint($b, 'node-b', 'node-a', !$replacement);
        $oldDialer = $replacement ? ($a->activeLinkSnapshot()['node-b'] ?? null) : null;
        $oldAcceptor = $replacement ? ($b->activeLinkSnapshot()['node-a'] ?? null) : null;
        [$dialer, $acceptor] = $replacement ? [$first, $second] : [$second, $first];
        $dialer[0]->startHandshake();
        $hello = $this->relayReplacement($dialer, $acceptor);
        $this->assertCount(1, $hello);
        $this->assertInstanceOf(PeerHelloDTO::class, $hello[0]);
        if ($replacement) {
            $this->assertNotNull($oldDialer);
            $this->assertNotNull($oldAcceptor);
            $this->resumeReplacement($dialer, $acceptor, $hello[0], $oldDialer, $oldAcceptor, $acceptorReplay, $dialerAnswers, $dialerReplay);
        } else {
            $this->assertNull($hello[0]->session);
            $welcome = $this->relayReplacement($acceptor, $dialer,
                $this->freshTopicFrames('node-a', $a->localStart(), 'node-b', $b->localStart()), behindWelcome: true)[0];
            $this->assertInstanceOf(PeerWelcomeDTO::class, $welcome);
            $this->assertTrue($welcome->keepNew);
            $this->relayReplacement($dialer, $acceptor, [
                new PeerSessionAckDTO(4),
                ...$this->freshTopicFrames('node-b', $b->localStart(), 'node-a', $a->localStart()),
            ]);
            $this->relayReplacement($acceptor, $dialer, [new PeerSessionAckDTO(4)]);
        }

        return [$first, $second];
    }

    /**
     * @param array{PeerLink, Socket} $dialer Replacement dialer
     * @param array{PeerLink, Socket} $acceptor Replacement acceptor
     * @param PeerHelloDTO $hello Claim sent by the dialer on the new link
     * @param PeerLink $oldDialer Previous writer on the dialing node
     * @param PeerLink $oldAcceptor Previous writer on the accepting node
     * @param list<PeerDTO|PeerSessionEnvelope> $acceptorReplay Ordered replay from the acceptor
     * @param list<PeerRtSyncStreamDTO> $dialerAnswers Answers to the acceptor's replay
     * @param list<PeerSessionEnvelope> $dialerReplay Numbered replay from the dialer
     */
    private function resumeReplacement(
        array $dialer,
        array $acceptor,
        PeerHelloDTO $hello,
        PeerLink $oldDialer,
        PeerLink $oldAcceptor,
        array $acceptorReplay,
        array $dialerAnswers,
        array $dialerReplay,
    ): void {
        $dialedSession = $oldDialer->nodeSession();
        $acceptedSession = $oldAcceptor->nodeSession();
        $this->assertNotNull($dialedSession);
        $this->assertNotNull($acceptedSession);
        $sessionId = $dialedSession->id;
        $this->assertNotNull($hello->session);
        $this->assertSame($sessionId, $hello->session->id);
        $this->assertSame($dialedSession->session->receivedThrough(), $hello->session->receivedThrough);
        $this->assertSame($oldAcceptor, $acceptedSession->writer());

        [$welcome] = $this->relayReplacement($acceptor, $dialer, [], behindWelcome: true);
        $this->assertInstanceOf(PeerWelcomeDTO::class, $welcome);
        $this->assertTrue($welcome->keepNew);
        $this->assertSame($sessionId, $welcome->session->id);
        $this->assertSame($acceptedSession->session->receivedThrough(), $welcome->session->receivedThrough);
        $this->relayReplacement($dialer, $acceptor, [new PeerResumeConfirmDTO($sessionId)]);
        $this->assertSame($oldDialer, $dialedSession->writer());
        $this->assertSame($oldAcceptor, $acceptedSession->writer());

        $this->relayReplacement($acceptor, $dialer, [new PeerResumeDecisionDTO($sessionId, true)]);
        $this->assertSame($dialedSession, $dialer[0]->nodeSession());
        $this->assertSame($dialer[0], $dialedSession->writer());
        $this->assertNull($acceptor[0]->nodeSession());
        $this->assertSame($oldAcceptor, $acceptedSession->writer(), 'The acceptor keeps its writer until traffic follows the decision');

        // The first normal frame proves resume to the acceptor while its old socket is still open.
        $dialerReceived = $dialedSession->session->receivedThrough();
        $this->relayReplacement($dialer, $acceptor, $dialerReplay === [] ? [new PeerSessionAckDTO($dialerReceived)] : $dialerReplay);
        $this->assertSame($acceptedSession, $acceptor[0]->nodeSession());
        $this->assertSame($acceptor[0], $acceptedSession->writer());

        $received = $acceptedSession->session->receivedThrough();
        if (!array_any($acceptorReplay, static fn (PeerDTO|PeerSessionEnvelope $frame): bool =>
            $frame instanceof PeerSessionEnvelope && $frame->acknowledged === $received)) {
            array_unshift($acceptorReplay, new PeerSessionAckDTO($received));
        }
        $this->relayReplacement($acceptor, $dialer, $acceptorReplay);

        $receivedAfterReplay = $dialedSession->session->receivedThrough();
        if ($receivedAfterReplay > $dialerReceived) {
            // An immediate RT answer can already occupy the write buffer when the receipt is queued.
            array_splice($dialerAnswers, $dialerAnswers === [] ? 0 : 1, 0, [new PeerSessionAckDTO($receivedAfterReplay)]);
        }
        $this->relayReplacement($dialer, $acceptor, $dialerAnswers);
    }

    /**
     * @param string $owner Node sending its first topic snapshots
     * @param string $ownerStart Start of the publisher's process
     * @param string $peer Node the owner learns about from the handshake
     * @param string $peerStart Start authenticated in the peer handshake
     * @return list<PeerSessionEnvelope> Membership snapshot, freeze snapshot, the new member, then the initial reader
     *         interest before receipts
     */
    private function freshTopicFrames(string $owner, string $ownerStart, string $peer, string $peerStart): array
    {
        $snapshot = new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, new MembershipPicture(
            [new PeerNodeEntry($owner, $owner, NodeRole::Master, [], null, $ownerStart)], new MembershipLeadershipClaim(0, false), null,
            PeerTestMembership::open(),
            PeerTestVoting::forRole($owner),
        ));
        $change = new PeerTopicChangeDTO(PeerTopicName::Membership, 2, new MembershipChange(
            new PeerNodeEntry($peer, $peer, NodeRole::Master, [], null, $peerStart),
        ));

        $freeze = new PeerFreezePartDTO(1, PeerFreezePartDTO::SNAPSHOT, 0, true, base64_encode((new FreezePicture(null, null))->toJson()));
        return [
            PeerSessionEnvelope::numbered(1, 0, $snapshot->toJson()),
            PeerSessionEnvelope::numbered(2, 0, $freeze->toJson()),
            PeerSessionEnvelope::numbered(3, 0, $change->toJson()),
            PeerSessionEnvelope::numbered(4, 0, PeerSourceInterestFrames::snapshot([], [])->toJson()),
        ];
    }

    /**
     * @param RtSyncStreamChannel $stream Stream whose write is answered
     * @param int $sequence Answered write
     * @param int $part Answered part
     * @param RtSyncStreamStatus $status Answer
     * @return PeerRtSyncStreamDTO The answer as the reading node sends it
     */
    private function answerOf(RtSyncStreamChannel $stream, int $sequence, int $part, RtSyncStreamStatus $status): PeerRtSyncStreamDTO
    {
        return new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack($stream->streamId, $sequence, $part, $status));
    }

    /**
     * @param list<PeerDTO> $frames Frames in their delivery order
     * @param RtSyncStreamChannel $stream Stream carrying the RT parts
     * @return list<array{int, int, bool}|array{ack: int}> RT positions and session receipts in that order
     */
    private function rtPartsAndReceipts(array $frames, RtSyncStreamChannel $stream): array
    {
        return array_map(function (PeerDTO $frame) use ($stream): array {
            if ($frame instanceof PeerSessionAckDTO) {
                return ['ack' => $frame->acknowledged];
            }
            $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $frame);
            $this->assertSame(RtSyncStreamFrame::KIND_PART, $frame->frame->kind);
            $this->assertSame($stream->streamId, $frame->frame->streamId);
            return [$frame->frame->sequence, $frame->frame->part, $frame->frame->final];
        }, $frames);
    }

    /**
     * @param PeerServer $server Real owner
     * @param string $local Local identity
     * @param string $remote Certified peer
     * @param bool $dialer Direction of the handshake
     * @return array{PeerLink, Socket} Endpoint and byte relay
     */
    private function replacementEndpoint(PeerServer $server, string $local, string $remote, bool $dialer): array
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            $this->assertTrue(socket_set_nonblock($socket));
        }
        $this->sockets[] = $pair[1];
        $link = new PeerLink($pair[0], $server, NodeIdentity::of($local, $local, NodeRole::Master, []), $dialer,
            new NamedPeerTestTransport($pair[0], $remote));
        new ReflectionMethod(PeerServer::class, 'addClient')->invoke($server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($server, $link);

        return [$link, $pair[1]];
    }

    /**
     * @param array{PeerLink, Socket} $from Sending endpoint
     * @param array{PeerLink, Socket} $to Actual receiving parser
     * @param ?list<PeerDTO|PeerSessionEnvelope> $expected Complete expected wire sequence, including session positions
     * @param bool $behindWelcome Whether the sequence is expected behind a welcome, which the caller checks itself
     * @param ?RtSyncStreamChannel $scheduledStream Outgoing stream to advance when the case drives its scheduled passes
     * @param ?list<string> $wire Physical lines including transport metadata
     * @return list<PeerDTO> Frames delivered byte for byte
     */
    private function relayReplacement(
        array $from,
        array $to,
        ?array $expected = null,
        bool $behindWelcome = false,
        ?RtSyncStreamChannel $scheduledStream = null,
        ?array &$wire = null,
    ): array {
        $bytes = '';
        do {
            if ($scheduledStream !== null) {
                $this->drain($scheduledStream);
            }
            $portion = PeerTestSession::drainWriter(...$from);
            $bytes .= $portion;
        } while ($portion !== '' && $scheduledStream?->hasWritableFrame());
        if ($bytes !== '') {
            $this->assertSame(strlen($bytes), socket_write($to[1], $bytes));
        }
        PeerTestSession::readAvailable($to[0]);

        $lines = $wire = $this->wireLines($bytes);
        if ($expected !== null) {
            $this->assertSame(array_map(static fn (PeerDTO|PeerSessionEnvelope $frame): string =>
                $frame instanceof PeerDTO ? $frame->toJson() : PeerSessionWire::line($frame), $expected),
                $behindWelcome ? array_slice($lines, 1) : $lines);
        }
        return array_map(PeerDTO::fromWire(...), $lines);
    }

    /**
     * Sends the endpoint's queued write whole, in one final part, and takes it off the wire before anyone reads it.
     *
     * @param array{PeerLink, Socket} $from Sending endpoint, its stream holding one write
     * @return PeerRtSyncStreamDTO The final part, for the case to deliver or to lose
     */
    private function wholeFinal(array $from): PeerRtSyncStreamDTO
    {
        $this->drain($from[0]->rtSyncStream());
        $from[0]->write();
        $final = $this->wireDtos($from[1]);
        $this->assertCount(1, $final);
        $this->assertInstanceOf(PeerRtSyncStreamDTO::class, $final[0]);
        $this->assertTrue($final[0]->frame->final);

        return $final[0];
    }

    /**
     * @param PeerDTO $frame Frame a case writes to a socket by hand
     * @return string Its line on the wire
     */
    private static function wire(PeerDTO $frame): string
    {
        return $frame->toJson() . "\n";
    }

    /**
     * @param PeerLink $link Link over a pair whose far end the case holds
     * @param Socket $farEnd That far end
     * @return list<PeerDTO> All frames the writer can emit in this stage, in wire order
     */
    private function writtenBy(PeerLink $link, Socket $farEnd): array
    {
        return array_map(PeerDTO::fromWire(...), $this->wireLines(PeerTestSession::drainWriter($link, $farEnd)));
    }

    /**
     * This node's master end of a peer link to node B, and node B's end of it, over a real socket
     * pair; the worker that reads the stream's collection hosts the agent the node signals.
     *
     * @return array{PeerLink, PeerLink, Socket, PeerServer, PeerServer} This node's link, node B's link, this node's
     *         socket, node B's peer server and this node's
     */
    private function peerLinks(): array
    {
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerRtSyncSink($this->master);
        Hilos::$cluster->registerAgentSignalSink($this->master);
        $peer = new PeerServer('127.0.0.1', 0, NodeIdentity::of('node-a', 'Node A', NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $this->master->registerServer($peer);
        $remote = new PeerServer('127.0.0.1', 0, NodeIdentity::of('node-b', 'Node B', NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            $this->assertTrue(socket_set_nonblock($socket));
            $this->sockets[] = $socket;
        }
        $here = new PeerLink($pair[0], $peer, NodeIdentity::of('node-a', 'Node A', NodeRole::Master, []), false,
            new PlainSocketTransport($pair[0]));
        new ReflectionProperty(PeerLink::class, 'remoteIdentity')->setValue($here, NodeIdentity::of('node-b', 'Node B', NodeRole::Master, []));
        $there = new PeerLink($pair[1], $remote, NodeIdentity::of('node-b', 'Node B', NodeRole::Master, []), true,
            new PlainSocketTransport($pair[1]));
        new ReflectionProperty(PeerLink::class, 'remoteIdentity')->setValue($there, NodeIdentity::of('node-a', 'Node A', NodeRole::Master, []));
        $this->openSession($peer, $here, 'node-b');
        $this->openSession($remote, $there, 'node-a');

        $this->hostOnReader();

        return [$here, $there, $pair[0], $remote, $peer];
    }

    /**
     * Opens, on a link the case built over a bare socket pair, the node session its server opens on a fresh
     * handshake: the link is the session's writer, and the server holds the session as it holds any other - it
     * waits for the answers to its RT stream and ends it.
     *
     * @param PeerServer $server Server the link belongs to
     * @param PeerLink $link Link whose linked node is already named
     * @param string $nodeId Node the link reaches
     * @return PeerNodeSession The session, its RT stream not opened yet
     */
    private function openSession(PeerServer $server, PeerLink $link, string $nodeId): PeerNodeSession
    {
        $this->assertTrue(new ReflectionMethod(PeerServer::class, 'applySession')
            ->invoke($server, $link, $nodeId, PeerTestStart::SAME, PeerSessionPlan::fresh(PeerTestSession::fresh()->id)));
        $session = $link->nodeSession();
        $this->assertInstanceOf(PeerNodeSession::class, $session);

        return $session;
    }

    /**
     * Node B's peer server with a session to each of three nodes, each on an active link over a real socket
     * pair, and a write of node B on each session's stream, out whole and waiting for the answer the case
     * gives by hand. A link's own end of its pair is the link's to close: a case may close it.
     *
     * @return array{PeerServer, array<string, PeerLink>, array<string, Socket>} Node B's peer server, its links and
     *         the far end of each link's pair, by the node each reaches
     */
    private function threePeerLinks(): array
    {
        $remote = new PeerServer('127.0.0.1', 0, NodeIdentity::of('node-b', 'Node B', NodeRole::Master, []),
            [], PeerTestTls::unread(), PeerTestMarkers::shared());
        [$links, $farEnds] = $this->linksWithAWrite($remote, ['node-a' => 'Node A', 'node-c' => 'Node C', 'node-d' => 'Node D']);

        return [$remote, $links, $farEnds];
    }

    /**
     * Gives node B's peer server a session to each named node, on an active link over a real socket pair, with a
     * write of node B on the session's stream, out whole and not answered.
     *
     * @param PeerServer $remote Node B's peer server
     * @param array<string, string> $nodes Name of each node to link, by its id
     * @return array{array<string, PeerLink>, array<string, Socket>} The links and the far end of each link's pair, by node
     */
    private function linksWithAWrite(PeerServer $remote, array $nodes): array
    {
        $links = [];
        $farEnds = [];
        foreach ($nodes as $nodeId => $nodeName) {
            $pair = [];
            $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
            foreach ($pair as $socket) {
                $this->assertTrue(socket_set_nonblock($socket));
            }
            $this->sockets[] = $pair[0];
            $link = new PeerLink($pair[1], $remote, NodeIdentity::of('node-b', 'Node B', NodeRole::Master, []), true,
                new PlainSocketTransport($pair[1]));
            new ReflectionProperty(PeerLink::class, 'remoteIdentity')->setValue($link, NodeIdentity::of($nodeId, $nodeName, NodeRole::Master, []));
            new ReflectionMethod(PeerServer::class, 'addClient')->invoke($remote, $link);
            new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($remote, $link);
            $this->openSession($remote, $link, $nodeId)->rtSyncStream()
                ->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1', ['owner' => null]), 'node-b');
            $links[$nodeId] = $link;
            $farEnds[$nodeId] = $pair[0];
        }
        $active = new ReflectionProperty(PeerServer::class, 'activeLinks');
        $active->setValue($remote, [...$active->getValue($remote), ...$links]);

        return [$links, $farEnds];
    }

    /**
     * @param PeerLink $link Link whose linked node answers a write on its session's stream applied
     * @param int $sequence Position of the write: the revision the stream took it under
     */
    private function answerRtWrite(PeerLink $link, int $sequence = 1): void
    {
        $link->rtSyncStream()->receive(RtSyncStreamFrame::ack($link->rtSyncStream()->streamId, $sequence, 0, RtSyncStreamStatus::Applied));
    }

    /** Starts the probe agent on the reading worker, in the roster of the worker server the master built. */
    private function hostOnReader(): void
    {
        $agents = $this->master->getAgentManagerDaemon();
        // What the worker server is built with, as the master builds it.
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this->master->worker, $agents);
        $agent = new RtSyncStreamTransportTestAgent();
        $agent->setWorkerClient($this->readerLink);
        $agents->addAgent(RtSyncStreamTransportTestAgent::AGENT_TYPE, $agent, 2, false);
        $agents->handleAgentStarted(new WorkerAgentStartedDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE,
            RtSyncStreamTransportTestAgent::AGENT_TYPE));
    }

    /** @return PeerCommandReplyDTO Node B's refusal of the command `cid-1`, forwarded to node A */
    private function commandReplyToNodeA(): PeerCommandReplyDTO
    {
        return new PeerCommandReplyDTO('node-b', 'node-a', new SignalDTO(
            new SignalSource(SignalSource::AGENT, RtSyncStreamTransportTestAgent::AGENT_TYPE),
            new SignalType(SignalTypeConstants::COMMAND_REPLY), new SignalName('cid-1'), CommandReplyDTO::error('cid-1', 'refused'),
        ));
    }

    /** @return PeerSignalDTO A signal from node B to the agent the reading worker hosts */
    private function signalToReader(): PeerSignalDTO
    {
        return new PeerSignalDTO('node-b', 'node-a', RtSyncStreamTransportTestAgent::AGENT_TYPE, null, new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::SYSTEM), new SignalName('after-the-write'),
            new SignalData(),
        ));
    }

    /** Mounts an empty DB context and announces DB collection interest on the reading worker. */
    private function subscribeReaderToDbCollection(): void
    {
        Hilos::$db = new RtSyncStreamTransportTestDbContext();
        $this->reader->send(new WorkerSourceInterestDTO([self::COLLECTION], [self::DB_COLLECTION], 2));
        $this->readerLink->read();
        $this->deliverToReader();
        $this->reader->received = [];
    }

    /** @return SignalDTO A DB create sync signal for the test DB collection */
    private function dbSyncCreatedSignal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::DB),
            new SignalType(SignalTypeConstants::DB_SYNC_CREATED),
            new SignalName(SignalConstants::DB_SYNC_CREATED),
            new DbSyncCreatedSignalData(self::DB_COLLECTION, '1', ['id' => 1]),
        );
    }

    /** @return PeerDbSyncDTO A DB create sync frame sent by node B */
    private function dbSyncCreatedFromNodeB(): PeerDbSyncDTO
    {
        return new PeerDbSyncDTO('node-b', SignalTypeConstants::DB_SYNC_CREATED, $this->dbSyncCreatedSignal());
    }

    /**
     * Moves frames both ways between the two nodes, through this node's master passes, until the
     * reading worker took the write and the signal.
     *
     * @param PeerServer $peer Receiving server whose work releases accepted control
     * @param PeerLink $here This node's link
     * @param PeerLink $there Node B's link
     * @param int $parts Parts the reading worker gets the write in
     */
    private function movePeerFrames(PeerServer $peer, PeerLink $here, PeerLink $there, int $parts): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
        for ($pass = 0; $pass < 256 && count($this->reader->received) < $parts + 1; $pass++) {
            $there->write();
            $here->read();
            $dispatch->invoke($this->master);
            $peer->onTick();
            $here->write();
            $there->read();
            $this->deliverToReader();
        }
    }

    /**
     * @param list<PeerDTO> $frames Captured frames
     * @return list<class-string<PeerDTO>> Frame types in wire order
     */
    private function frameTypes(array $frames): array
    {
        return array_map(static fn (PeerDTO $frame): string => $frame::class, $frames);
    }

    /**
     * @param Socket $socket One end of the pair, this node's unless a case reads what this node wrote
     * @return list<PeerDTO> Frames the other end wrote so far, in order
     */
    private function wireDtos(Socket $socket): array
    {
        $bytes = '';
        while (($chunk = socket_read($socket, 65536)) !== false && $chunk !== '') {
            $bytes .= $chunk;
        }

        return array_map(PeerDTO::fromWire(...), $this->wireLines($bytes));
    }

    /**
     * @param string $bytes Bytes drained from a peer socket
     * @return list<string> Wire lines without their delimiters
     */
    private function wireLines(string $bytes): array
    {
        return array_values(array_filter(explode("\n", $bytes), static fn (string $line): bool => $line !== ''));
    }

    /**
     * A master-side worker link over a real socket pair, registered by its own frame.
     *
     * @param int $workerIndex Index the worker registers under
     * @return array{RtSyncStreamTransportTestWorker, WorkerClient} Worker end and the master's link
     */
    private function link(int $workerIndex): array
    {
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            $this->assertTrue(socket_set_nonblock($socket));
            $this->sockets[] = $socket;
        }
        $worker = new RtSyncStreamTransportTestWorker($pair[0]);
        $link = new RtSyncStreamTransportTestWorkerClient($pair[1], $this->master->getAgentManagerDaemon(), $this->master->worker);
        $link->setRtSyncStreamWake($this->master->wakeRtSyncStream(...));
        // What the worker server hands a link it accepts, as it was handed it by the master.
        $link->setRtSyncStreamHold(new ReflectionProperty(WorkerServer::class, 'rtSyncStreamHold')->getValue($this->master->worker));
        $this->master->worker->adopt($link);
        $slot = array_key_last($this->master->worker->getClients());
        new ReflectionMethod(DaemonManager::class, 'watchWorkerReplicaFreezePreparations')
            ->invoke($this->master, $this->master->worker, $slot, $link);
        $worker->send(new WorkerRegisterDTO($workerIndex, false, 1));
        $link->read();
        $this->assertTrue($link->isRegistered());
        $link->write();
        $worker->read();

        return [$worker, $link];
    }

    /**
     * The worker streams a row too long for one part; the master's end of the stream answers on its own pump, which
     * the loop runs ahead of the dispatch, until the worker has written the last part.
     *
     * @param RtSyncStreamTransportTestWorker $source Worker end of the link
     * @param WorkerClient $sourceLink The master's end of it
     */
    private function streamTwoPartWrite(RtSyncStreamTransportTestWorker $source, WorkerClient $sourceLink): void
    {
        $source->stream->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]));
        for ($pass = 0; $pass < 64 && !end($source->written)->final; $pass++) {
            $sourceLink->read();
            $this->drain($sourceLink->rtSyncStream());
            $sourceLink->write();
            $source->read();
        }
    }

    /**
     * @param string $name Name of the answer
     * @param string $acceptKey Socket it is addressed to
     * @param SignalDataInterface $data What it says
     * @return WorkerAgentMessageDTO An agent's answer to one browser, as the worker writes it to its master
     */
    private function answerSocket(string $name, string $acceptKey, SignalDataInterface $data): WorkerAgentMessageDTO
    {
        return new WorkerAgentMessageDTO(RtSyncStreamTransportTestAgent::AGENT_TYPE, new SignalDTO(
            new SignalSource(SignalSource::AGENT, RtSyncStreamTransportTestAgent::AGENT_TYPE),
            new SignalType(SignalTypeConstants::WS_USER), new SignalName($name), new WebSocketSignalData($data, $acceptKey),
        ));
    }

    /**
     * @param string $signalType One of the SignalTypeConstants values
     * @return bool Whether the master's router holds a signal of the type it has not dispatched yet
     */
    private function routerHolds(string $signalType): bool
    {
        foreach (new ReflectionProperty(SignalRouter::class, 'queuedSignals')->getValue(Hilos::$sr) as $entry) {
            if ($entry instanceof SignalDTO && $entry->signalType->getType() === $signalType) {
                return true;
            }
        }

        return false;
    }

    /** Moves parts to the reading worker and its answers back until it has taken what was queued. */
    private function deliverToReader(): void
    {
        for ($round = 0; $round < 64 && $this->readerLink->hasPendingWrite(); $round++) {
            $this->readerLink->write();
            $this->reader->read();
            $this->readerLink->read();
        }
    }

    /**
     * Runs this node's master passes over its own FIFO and moves what they queued to the reading worker, until the
     * worker took the given number of frames or the passes run out.
     *
     * @param int $frames Frames the reading worker is to have taken
     */
    private function dispatchToReader(int $frames): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignalsWithinBudget');
        for ($pass = 0; $pass < 128 && count($this->reader->received) < $frames; ++$pass) {
            $dispatch->invoke($this->master);
            $this->deliverToReader();
        }
    }

    /** @return list<int> Values of row-1 in the order the reading worker took its operations */
    private function deliveredValues(): array
    {
        return array_map(static fn (RtSyncStreamOperation $operation): int => RtRowValues::nativeMap($operation->row)['value'],
            $this->reader->delivered);
    }

    /**
     * @param RtSyncStreamChannel $channel End to advance until only credit or input moves it
     */
    private function drain(RtSyncStreamChannel $channel): void
    {
        while ($channel->pump(new RtWorkBudget())) {
        }
    }

    /** @return RtSyncStreamFrame A whole first part of a stream nobody on these links opened */
    private function staleFrame(): RtSyncStreamFrame
    {
        $frames = [];
        $other = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$frames): void {
                $frames[] = $frame;
            },
            static function (): void {
            },
        );
        $other->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-9', ['blob' => 'stale']));

        return $frames[0];
    }
    public function testTheReceivingClaimCopyWaitsForItsAuthorsRtPrefix(): void
    {
        [$local, $remote, [$here, $there]] = $this->replacementServers();
        $initial = [new PeerRtClaimEntry(RtSyncStreamTransportTestAgent::AGENT_TYPE,
            RtSyncStreamTransportTestAgent::AGENT_TYPE, null, [self::COLLECTION])];
        $remote->announceRtClaims($initial);
        $this->assertEquals([new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 1, new RtClaimsPicture($initial))],
            $this->relayReplacement($there, $here));
        $local->onTick();
        $this->assertEquals($initial, $local->freshRtClaimPicture($here[0]->nodeSession())?->claims);
        $there[0]->rtSyncStream()->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $remote->announceRtClaims([]);
        $frames = $this->relayReplacement($there, $here);
        $this->assertSame([PeerRtSyncStreamDTO::class, PeerTopicChangeDTO::class], $this->frameTypes($frames));
        $this->assertEquals(new PeerTopicChangeDTO(PeerTopicName::RtClaims, 2, new RtClaimsChange([])), $frames[1]);
        $local->onTick();
        $this->assertEquals($initial, $local->freshRtClaimPicture($here[0]->nodeSession())?->claims);

        $this->drain($here[0]->rtSyncStream());
        $this->relayReplacement($here, $there);
        $this->relayReplacement($there, $here, scheduledStream: $there[0]->rtSyncStream());
        $this->dispatchToReader(2);
        $local->onTick();
        $this->assertSame([], $local->freshRtClaimPicture($here[0]->nodeSession())?->claims);
    }

    /** A peer restart for another agent can reach the master while the addressed agent's signal still waits. */
    public function testRestartFollowsOnlyTheHeldSignalForItsAgent(): void
    {
        $handedOff = [];
        $door = $this->createStub(AgentRestartDoor::class);
        $door->method('requestPeerAgentRestart')->willReturnCallback(static function (PeerAgentRestartDTO $restart) use (&$handedOff): void {
            $handedOff[] = $restart->agentIndex;
        });
        [$local, $remote, [$here, $there]] = $this->replacementServers($door);
        $this->mountPeerPlacement($local);
        $this->reader->received = [];
        $outgoing = $there[0]->rtSyncStream();
        $outgoing->send(new RtSyncCreatedSignalData(self::COLLECTION, 'row-1',
            ['blob' => str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES)]), 'node-b');
        $there[0]->sendFrame($this->signalToReader());
        $outcomes = [];
        foreach (['2', null] as $index) {
            $restart = new PeerAgentRestartDTO($index === null ? 'same' : 'other', 'node-b',
                RtSyncStreamTransportTestAgent::AGENT_TYPE, $index, 'node-a', false);
            $remote->request('node-a', $restart, static function (PeerRequestOutcome $answer) use ($restart, &$outcomes): void {
                $outcomes[$restart->correlationId] = $answer;
            });
        }
        $this->relayReplacement($there, $here);
        $local->onTick();
        $this->drain($here[0]->rtSyncStream());
        $this->relayReplacement($here, $there);
        $remote->onTick();
        $this->assertSame(['2'], $handedOff);
        $this->assertEquals(['other' => new PeerRequestOutcome(DeliveryOutcome::Done)], $outcomes);
        $this->assertSame([], $this->reader->applied);

        $this->relayReplacement($there, $here, scheduledStream: $outgoing);
        $this->dispatchToReader(2);
        $local->onTick();
        $this->dispatchToReader(3);
        $this->relayReplacement($here, $there);
        $remote->onTick();
        $this->assertSame(['2', null], $handedOff);
        $this->assertEquals(['other' => new PeerRequestOutcome(DeliveryOutcome::Done), 'same' => new PeerRequestOutcome(DeliveryOutcome::Done)],
            $outcomes);
        $this->assertSame([WorkerRtSyncStreamDTO::class, WorkerRtSyncStreamDTO::class, DaemonAgentMessageDTO::class], $this->reader->received);
    }

    /**
     * @param PeerLink $link Original writer that admits the signal before a cut
     * @return PeerSessionEnvelope Expected replay of the position admitted on that writer
     */
    private function packSignalBeforeCut(PeerLink $link): PeerSessionEnvelope
    {
        $signal = $this->signalToReader();
        $held = $link->nodeSession();
        $json = PeerSessionWire::packAfter($signal->toJson(), $signal->frameDelivery(), $held->outgoingRtRevision());
        $position = $held->session->nextPosition();
        $link->sendFrame($signal);
        return PeerSessionEnvelope::numbered($position, $held->session->receivedThrough(), $json);
    }

    /**
     * @param PeerServer $server Local receiver of placement traffic
     * @param string $nodeId Node running the master's worker server
     * @return ClusterPlacement Live placement with the master's worker executor
     */
    private function mountPeerPlacement(PeerServer $server, string $nodeId = 'node-a'): ClusterPlacement
    {
        $placement = new ClusterPlacement($nodeId, $server, $this->master->worker);
        Hilos::$cluster->registerPlacement($placement);
        new ReflectionProperty(PeerServer::class, 'placement')->setValue($server, $placement);

        return $placement;
    }

}

/**
 * The worker end of one link: its own stream automaton over the real socket and the worker factory.
 */
final class RtSyncStreamTransportTestWorker
{
    public readonly RtSyncStreamChannel $stream;
    /** @var list<RtSyncStreamFrame> Parts this end wrote */
    public array $written = [];
    /** @var list<RtSyncStreamFrame> Answers this end read */
    public array $answers = [];
    /** @var list<RtSyncStreamOperation> Operations this end applied */
    public array $delivered = [];
    /** @var list<string> What this end applied, in order: a write by its row, a snapshot by its collection */
    public array $applied = [];
    /** @var list<array<string, array<string, mixed>>> Rows read from each completed worker snapshot */
    public array $snapshotRows = [];
    /** @var list<array{string, ?int, int, array<string, float>}> Collection, announcement, original position and stale rows */
    public array $snapshotHeaders = [];
    /** @var list<class-string<WorkerDTO>> Parts and other frames this end read, in order; answers are not counted */
    public array $received = [];
    /** @var list<WorkerRtStalenessMessageDTO> Freshness frames this end read, in order */
    public array $staleness = [];
    /** @var list<WorkerPageAccessReassessConnectionsMessageDTO> Connection reassessments this end read, in order */
    public array $reassessments = [];
    /** @var list<array{string, string, ?float}> Applied writes and freshness notices by row, in socket order */
    public array $replicaEvents = [];
    /** @var list<string> Agents whose start this end read, in order */
    public array $started = [];
    /** @var list<string> Agents whose stop this end read, in order */
    public array $stopped = [];
    private string $buffer = '';

    /**
     * @param Socket $socket Worker end of the pair
     */
    public function __construct(private readonly Socket $socket)
    {
        $this->stream = new RtSyncStreamChannel(
            function (RtSyncStreamFrame $frame): void {
                if ($frame->isPart()) {
                    $this->written[] = $frame;
                }
                $this->writeRaw(new WorkerRtSyncStreamDTO($frame));
            },
            function (RtSyncStreamOperation|RtSyncStreamSnapshot $operation, Closure $settled): ?Generator {
                if ($operation instanceof RtSyncStreamSnapshot) {
                    return $this->take($operation, $settled);
                }
                $this->delivered[] = $operation;
                $this->applied[] = 'write ' . $operation->stateId;
                $this->replicaEvents[] = ['write', $operation->stateId, null];
                $settled(true);

                return null;
            },
        );
    }

    /**
     * Takes a snapshot's rows as they are read, and answers it once it is whole.
     *
     * @param RtSyncStreamSnapshot $snapshot Snapshot handed over at its head
     * @param Closure(bool): void $settled Its answer
     * @return Generator<int, RtWork, int, void> The taking, on the stream's allowance
     */
    private function take(RtSyncStreamSnapshot $snapshot, Closure $settled): Generator
    {
        $rows = [];
        while (!$snapshot->isWhole() || $snapshot->hasRows()) {
            $portion = $snapshot->takeRows();
            foreach ($portion?->ids ?? [] as $offset => $rowId) {
                $rows[$rowId] = RtRowValues::nativeMap($portion->values[$offset]);
            }
            yield new RtWork();
        }
        $this->snapshotRows[] = $rows;
        $this->snapshotHeaders[] = [$snapshot->collectionKey, $snapshot->announcement, $snapshot->revision, $snapshot->staleRows()];
        $this->applied[] = 'snapshot ' . $snapshot->collectionKey;
        $settled(true);
    }

    /**
     * @param WorkerDTO $message Message the worker sends its master
     */
    public function send(WorkerDTO $message): void
    {
        $this->writeRaw($message);
    }

    /**
     * @param WorkerDTO $message One frame, written whole to the socket
     */
    public function writeRaw(WorkerDTO $message): void
    {
        $bytes = $message->toJson() . "\n";
        TestCase::assertSame(strlen($bytes), socket_write($this->socket, $bytes));
    }

    /** Reads what the master wrote, through the worker factory; stream frames go to this end's automaton. */
    public function read(): void
    {
        while (($bytes = socket_read($this->socket, 65536)) !== false && $bytes !== '') {
            $this->buffer .= $bytes;
        }
        while (($end = strpos($this->buffer, "\n")) !== false) {
            $message = WorkerDTO::factoryWorkerDTO(substr($this->buffer, 0, $end));
            $this->buffer = substr($this->buffer, $end + 1);
            if (!$message instanceof WorkerRtSyncStreamDTO || $message->frame->isPart()) {
                $this->received[] = $message::class;
            }
            if ($message instanceof WorkerRtStalenessMessageDTO) {
                $this->staleness[] = $message;
                foreach ($message->stateIds as $stateId) {
                    $this->replicaEvents[] = ['staleness', $stateId, $message->since];
                }
            }
            if ($message instanceof WorkerPageAccessReassessConnectionsMessageDTO) {
                $this->reassessments[] = $message;
            }
            if ($message instanceof AgentStartDTO) {
                $this->started[] = $message->agentId;
            }
            if ($message instanceof AgentStopDTO) {
                $this->stopped[] = $message->agentId;
            }
            if ($message instanceof WorkerRtSyncStreamDTO) {
                if (!$message->frame->isPart()) {
                    $this->answers[] = $message->frame;
                }
                $this->stream->receive($message->frame);
            }
        }
    }
}

/** Injects a refusal of the separate freeze frame on an otherwise live socket. */
final class RtSyncStreamTransportTestWorkerClient extends WorkerClient
{
    public bool $refuseFreeze = false;
    public ?float $refuseFreezeAt = null;

    /** @param string $message Original worker IPC line */
    public function send(string $message): void
    {
        if (($this->refuseFreeze || $this->refuseFreezeAt !== null) && str_contains($message, WorkerConstants::MESSAGE_RT_STALENESS)) {
            $frame = WorkerDTO::factoryWorkerDTO($message);
            if ($frame instanceof WorkerRtStalenessMessageDTO && $frame->since !== null
                && ($this->refuseFreeze || $frame->since === $this->refuseFreezeAt)) {
                throw new LogicException('Worker freeze enqueue refused');
            }
        }
        parent::send($message);
    }
}

/**
 * A real master without processes: its router, agent manager, dispatch and worker server.
 */
final class RtSyncStreamTransportTestManager extends DaemonManager
{
    public RtSyncStreamTransportTestWorkerServer $worker;

    /** The master's own router, which writes down what it queues */
    public RtSyncStreamTransportTestRouter $router;

    public function __construct()
    {
        parent::__construct();
        $this->worker = new RtSyncStreamTransportTestWorkerServer($this->getAgentManagerDaemon());
        $this->registerServer($this->worker);
    }

    /** Runs the same dispatch pass the daemon's loop runs. */
    public function drain(): void
    {
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($this);
    }

    /** @return SignalRouter The master's own router */
    protected function createSignalRouter(): SignalRouter
    {
        $this->router = new RtSyncStreamTransportTestRouter();

        return $this->router;
    }

    /** @return AgentManagerDaemon Empty roster without project factories */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new RtSyncStreamTransportTestAgents();
    }
}

/**
 * The master's router, writing down what it queues.
 */
final class RtSyncStreamTransportTestRouter extends SignalRouter
{
    /** @var list<string> What it queued, in order: an answer to one browser by name and socket, any other signal by type */
    public array $queued = [];

    public function queueSignal(
        SignalSourceInterface $signalSource,
        SignalTypeInterface $signalType,
        SignalNameInterface $signalName,
        SignalDataInterface $signalData,
    ): void {
        $this->queued[] = $signalType->getType() === SignalTypeConstants::WS_USER && $signalData instanceof WebSocketSignalData
            ? $signalName->getName() . ' ' . $signalData->targetAcceptKey
            : $signalType->getType();
        parent::queueSignal($signalSource, $signalType, $signalName, $signalData);
    }
}

final class RtSyncStreamTransportTestAgents extends AgentManagerDaemon
{
    /**
     * @param string $agentType Requested type
     * @param ?string $agentIndex Requested index
     * @return AgentDaemonInterface The probe agent, the one type these transport tests start
     * @throws AgentDaemonCreationFailedException If a test unexpectedly starts another agent
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        if ($agentType === RtSyncStreamTransportTestAgent::AGENT_TYPE && $agentIndex === null) {
            return new RtSyncStreamTransportTestAgent();
        }

        throw new AgentDaemonCreationFailedException('Unexpected test agent start');
    }
}

final class RtSyncStreamTransportTestWorkerServer extends WorkerServer
{
    /**
     * @param AgentManagerDaemon $agents The master's roster, which the worker server starts and stops agents in
     */
    public function __construct(AgentManagerDaemon $agents)
    {
        // What the daemon's constructor hands it, without the process environment the rest of it reads.
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $agents);
    }

    /**
     * @param WorkerClient $client Link the master dispatch walks
     */
    public function adopt(WorkerClient $client): void
    {
        $this->addClient($client);
    }

    /**
     * @param string $agentType Singleton agent the master stops on its worker
     */
    public function stopHere(string $agentType): void
    {
        $this->stopAgent($agentType);
    }

    /**
     * @param string $agentType Singleton agent the master starts, or holds for the report of its earlier stop
     */
    public function startHere(string $agentType): void
    {
        $this->startAgent($agentType);
    }

    /** Runs the pass a fact releases starts held for a stop report to, which the loop runs in the daemon. */
    public function advanceStartsAwaitingStopReport(): void
    {
        new ReflectionMethod(WorkerServer::class, 'advanceAgentsAwaitingStopReport')->invoke($this);
    }

    protected function onStart(): void
    {
    }
}

final class RtSyncStreamTransportTestAgent extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = 'stream_signal_probe';

    /** What it writes down when the master handles its start */
    public const string STARTED = 'started';

    /** What it writes down when the master handles its stop, its link's stream through with every part it took */
    public const string STOPPED = 'stopped';

    /** What it writes down when the master handles its stop while its link's stream still reads a part */
    public const string STOPPED_WHILE_READING = 'stopped while reading';

    /** @var list<string> What the master told it, in order */
    public array $heard = [];

    public function onStart(): void
    {
        $this->heard[] = self::STARTED;
        parent::onStart();
    }

    public function onStop(): void
    {
        $this->heard[] = $this->getWorkerClient()->rtSyncStream()->isReading() ? self::STOPPED_WHILE_READING : self::STOPPED;
        parent::onStop();
    }

    /** @return bool This fixture lives on the reading worker's link without a process of its own */
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}

/**
 * The project facade of the case whose probe agent is declared for every node, so the node starts it again by itself
 * once the worker hosting it is gone.
 */
abstract class RtSyncStreamTransportTestHilos extends Hilos
{
    public const array AGENTS = [
        RtSyncStreamTransportTestAgent::AGENT_TYPE => [AgentRegistryKey::SCOPE => AgentScope::NODE],
    ];
}

/** Project declaration for the managed worker handoff. */
abstract class RtSyncStreamTransportPlacementHilos extends Hilos
{
    public const array AGENTS = [
        RtSyncStreamTransportTestAgent::AGENT_TYPE => [
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];
}

/** Empty DB context stub for transport tests that forward DB sync without mounting ORM collections. */
final class RtSyncStreamTransportTestDbContext extends HilosDbContext
{
}
