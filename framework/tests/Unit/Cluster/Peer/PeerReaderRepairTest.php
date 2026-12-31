<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use ArrayObject;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Closure;
use EventBase;
use Generator;
use Hilos\Cluster\ClientLocation;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerRtReplicaOfferDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerRtSnapshotOutcome;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionEnvelope;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\SourceInterestPicture;
use Hilos\Cluster\RtSyncMesh;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PendingPageDelivery;
use Hilos\Core\Daemon\RtHolderQuery;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceReaderMap;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamDecoder;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Runtime\State\Item\HilosClusterNode as StateHilosClusterNode;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestRtContext;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestWorkerServer;
use Hilos\Tests\Unit\ReaderNativeAgents;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;
use SplQueue;

require_once dirname(__DIR__, 2) . '/DaemonManagerRtSyncPeerTest.php';
require_once dirname(__DIR__, 2) . '/DaemonManagerReaderInterestNativeTest.php';

/** The private preparation window is shorter than a stand tick; both real peer protocols run in this process. */
final class PeerReaderRepairTest extends TestCase
{
    private ?EnvAccessor $previousEnv;
    private ?ClusterContext $previousCluster;
    private ?RtContext $previousRuntime;
    private ?SignalRouter $previousRouter;

    /** @var array<string, string|false> Original process environment */
    private array $previousValues = [];

    /** @var list<Socket> Sockets retained until every cursor has settled */
    private array $sockets = [];

    /**
     * Deferred reports from either writer can change the reader map only while that writer is current.
     *
     * @param bool $empty Whether the replacement withdraws all interest
     * @param bool $preparing Whether the old report has begun private preparation
     */
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testAcceptedInterestSurvivesWriterReplacementInBothDirections(bool $empty, bool $preparing): void
    {
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        // L1 was dialed by B; the preferred L2 is dialed by A.
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $initial = $empty ? ['retired'] : [];
        PeerSourceInterestFrames::publish($a, $initial, $initial);
        PeerSourceInterestFrames::publish($b, $initial, $initial);
        $this->relay($oldA, $oldB);
        $this->relay($oldB, $oldA);
        $mapA = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($a);
        $mapB = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($b);
        $queues = [new SplQueue(), new SplQueue()];
        $bindings = [];
        foreach ([$a, $b] as $index => $server) {
            $queue = $queues[$index];
            $bindings[$index] = static function (Closure $delivery) use ($queue): void {
                $queue->enqueue($delivery(SignalDispatcherFixture::direct()));
            };
            $server->setSourceInterestDelivery($bindings[$index]);
        }
        $rt = $empty ? [] : ['rows', 'second'];
        $db = $empty ? [] : ['records', 'second-db'];
        PeerSourceInterestFrames::publish($a, $rt, $db);
        PeerSourceInterestFrames::publish($b, $rt, $db);
        $change = PeerSourceInterestFrames::change($rt, $db, $empty ? 3 : 2);
        // The membership snapshot, freeze snapshot, membership change and interest snapshot take the first four positions in each direction.
        self::assertEquals($empty ? [new PeerSessionAckDTO(5), $change] : [$change], $this->relay($oldA, $oldB));
        self::assertEquals([new PeerSessionAckDTO($empty ? 6 : 5), $change], $this->relay($oldB, $oldA));
        $oldCursors = [];
        foreach ($queues as $queue) {
            self::assertCount(1, $queue);
            $delivery = $queue->dequeue();
            // An older finite source head, or private preparation of the report itself.
            $oldCursors[] = new SignalDispatch(null, static function () use ($delivery, $preparing): Generator {
                if (!$preparing) {
                    for ($visit = 0; $visit < 64; ++$visit) {
                        yield;
                    }
                }
                yield from $delivery;
            });
            $oldCursors[array_key_last($oldCursors)]->runPortion($preparing ? ($empty ? 3 : 6) : 1);
            self::assertTrue($oldCursors[array_key_last($oldCursors)]->hasWork());
        }
        $this->assertReport($mapA, 'node-b', $initial, $initial);
        $this->assertReport($mapB, 'node-a', $initial, $initial);

        [$newA, $newB] = $this->connect($a, $b, true);
        self::assertTrue($oldA[0]->shouldClose(), 'The side that dialed the winner closes the replaced link');
        self::assertTrue($oldB[0]->isReplaced());
        self::assertFalse($oldB[0]->shouldClose(), 'The side that switched first waits for that close');
        foreach ($oldCursors as $cursor) {
            $cursor->runPortion(256);
            self::assertFalse($cursor->hasWork());
        }
        foreach ($queues as $queue) {
            self::assertCount(0, $queue, 'The same session takes no replacement picture');
        }
        $this->assertReport($mapA, 'node-b', $rt, $db);
        $this->assertReport($mapB, 'node-a', $rt, $db);
        foreach ([[$a, $newA], [$b, $newB]] as [$server, $route]) {
            $server->streamRtSnapshotToNode($server === $a ? 'node-b' : 'node-a', $empty ? 'retired' : 'rows', RtSnapshotScope::whole(), false);
            $frames = $this->take($route);
            self::assertCount($empty ? 0 : 1, $frames, 'Interest filters must stop retired delivery and admit expanded delivery');
            foreach ($frames as $frame) {
                self::assertInstanceOf(PeerRtSyncStreamDTO::class, $frame);
                $snapshot = json_decode($frame->frame->data, true);
                self::assertSame(RtSyncStreamSnapshot::SIGNAL_TYPE, $snapshot[RtSyncStreamOperation::FIELD_SIGNAL_TYPE]);
                self::assertSame('rows', $snapshot[RtSyncStreamOperation::FIELD_COLLECTION_KEY]);
                self::assertSame($server === $a ? 'node-a' : 'node-b', $snapshot[RtSyncStreamOperation::FIELD_ORIGIN_NODE_ID]);
            }
        }
        self::assertSame(['node-b'], $a->linkedNodeIds());
        self::assertSame(['node-a'], $b->linkedNodeIds());
        $a->removeSourceInterestDelivery($bindings[0]);
        $b->removeSourceInterestDelivery($bindings[1]);
    }

    public function testAnAcceptedVersionStillTakesItsSnapshotWhenTheReaderAnnouncesLeave(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $this->acknowledgeBootstrap($oldA, $oldB);
        $held = $oldA[0]->nodeSession();
        $recipient = $oldB[0]->nodeSession();
        $reader = new ReaderRepairManager();
        $read = $this->readerTurn($b, $reader, $collection);
        $effects = $this->sourceAnswerEffects($reader, $collection);
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$a]);
        $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(
            'owner', [$collection], keysByCollection: [$collection => ['s0']],
        ));
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'small']]);
        Hilos::$cluster->registerRtSyncSink($owner);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($owner, $loop);
        $this->phase($owner, 'attachSignalDispatchEventLoop');
        try {
            $busy = true;
            SignalDispatcherFixture::queue($owner, static function () use (&$busy): Generator {
                while ($busy) {
                    yield;
                }
            });
            PeerSourceInterestFrames::publish($b, [$collection], ['records']);
            self::assertEquals([PeerSourceInterestFrames::change([$collection], ['records'], 2)], $this->relay($oldB, $oldA));
            self::assertSame(5, $held->session->receivedThrough());
            new ReflectionMethod(PeerServer::class, 'onNodeLeaving')->invoke($a, $held, null);
            $map = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($a);
            $busy = false;
            $this->drainManager($owner);
            $this->assertReport($map, 'node-b', [], []);
            $lines = $this->takeLines($oldA);
            $delivered = array_values(array_filter(array_map(PeerDTO::fromWire(...), $lines),
                static fn (PeerDTO $frame): bool => !$frame instanceof PeerSessionAckDTO));
            self::assertCount(2, $delivered);
            $part = array_find($delivered, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO);
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $part);
            self::assertTrue($part->frame->final);
            $answer = PeerSourceInterestAnsweredDTO::forVersion('node-a', 2, []);
            $this->assertMarkedAnswer($lines, $answer, $part->frame->sequence);

            $this->phase($owner, 'attachRtOwnershipEventLoop');
            $owner->getAgentManagerDaemon()->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('owner'));
            $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
            $this->phase($owner, 'dispatchRtOwnership');
            $this->drainManager($owner);
            $ownership = $this->relay($oldA, $oldB, $read);
            self::assertFalse(array_any($ownership, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO));

            [$newA, $newB] = $this->connect($a, $b, true, array_merge($delivered, $ownership), readAtB: $read);
            self::assertSame($held, $newA[0]->nodeSession());
            self::assertSame($recipient, $newB[0]->nodeSession());
            self::assertSame([[spl_object_id($recipient), $answer->toArray(), $part->frame->sequence, 'small']], $effects->getArrayCopy());
            $this->drainManager($owner);
            $this->assertReport($map, 'node-b', [$collection], ['records']);
            self::assertSame([], $this->take($newA));
        } finally {
            $this->phase($owner, 'discardSignalDispatch');
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnAcceptedHolderQueryRetainsItsOriginGroupsThroughLeave(bool $betweenGroups): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$routeA, $routeB] = $this->connect($a, $b, false);
        $this->acknowledgeBootstrap($routeA, $routeB);
        $held = $routeA[0]->nodeSession();
        $owner = new ReaderRepairManager();
        $owner->registerServer($a);
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $rows = ['d' => ['id' => 'd', 'name' => 'Ada'], 'e' => ['id' => 'e', 'name' => 'Grace']];
        RtSnapshot::replace($collection, $rows);
        $origins = $owner->getAgentManagerDaemon()->rtReplicaOriginMap();
        $origins->note('node-d', $collection, ['d']);
        $origins->note('node-e', $collection, ['e']);
        Hilos::$cluster->registerRtSyncSink($owner);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($owner, $loop);
        $this->phase($owner, 'attachSignalDispatchEventLoop');
        try {
            PeerSourceInterestFrames::publish($b, [$collection], []);
            $b->sendRtSnapshotQueryToNode($routeB[0]->nodeSession(), [$collection]);
            self::assertEquals([
                PeerSourceInterestFrames::change([$collection], [], 2),
                new PeerRtSnapshotQueryDTO('node-b', [$collection]),
            ], $this->relay($routeB, $routeA));
            self::assertSame(6, $held->session->receivedThrough());
            $leave = static fn () => new ReflectionMethod(PeerServer::class, 'onNodeLeaving')->invoke($a, $held, null);
            if ($betweenGroups) {
                $offered = 0;
                $a->setPeerRefusalFactory(static function (PeerDTO $frame) use ($leave, &$offered): null {
                    if ($frame instanceof PeerRtReplicaOfferDTO && ++$offered === 2) {
                        $leave();
                    }

                    return null;
                });
            } else {
                $leave();
            }
            $this->drainManager($owner);

            $frames = $this->take($routeA);
            $offers = array_values(array_filter($frames, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtReplicaOfferDTO));
            self::assertEquals([
                new PeerRtReplicaOfferDTO('node-d', $collection, ['d' => $rows['d']]),
                new PeerRtReplicaOfferDTO('node-e', $collection, ['e' => $rows['e']]),
            ], $offers);
            $a->sendRtReplicaOfferToNode($held, 'node-d', $collection, ['d' => $rows['d']]);
            self::assertSame([], $this->take($routeA), 'A new offer observes the current reader filter');
        } finally {
            $this->phase($owner, 'discardSignalDispatch');
            $loop->close();
        }
    }

    public function testAnAcceptedVersionTakesItsSnapshotBeforeTheNextVersionExposesAMissedPublication(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $owner = $this->scriptedReader($network, $loop);
            $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
            $reader = new ReaderRepairManager();
            $effects = $this->sourceAnswerEffects($reader, $collection);
            $network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($reader));
            $network->within('b', static fn () => RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'before gap']]));
            $pipe = $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($owner));
            $network->run();
            $initialOutput = count($pipe->deliveredFrames('b'));
            $effects->exchangeArray([]);

            $network->within('a', static function () use ($network, $collection): void {
                $peer = $network->server('a');
                [$session] = $peer->rtSnapshotSessions();
                PeerSourceInterestFrames::publish($peer, [$collection], []);
                $nextPosition = $session->session->nextPosition();
                // A nonfinite value in the local report cannot be admitted for delivery.
                PeerSourceInterestFrames::publish($peer, [$collection], [NAN]);
                self::assertSame($nextPosition, $session->session->nextPosition());
                PeerSourceInterestFrames::publish($peer, [$collection], ['records']);
                self::assertSame($nextPosition + 1, $session->session->nextPosition());
            });
            $network->run();
            $network->within('b', fn () => $this->drainManager($owner));
            $network->run();

            $lines = array_slice($pipe->deliveredFrames('b'), $initialOutput);
            $parts = array_values(array_filter(array_map(PeerDTO::fromWire(...), $lines),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO && $frame->frame->isPart()));
            self::assertCount(1, $parts);
            self::assertTrue($parts[0]->frame->final);
            $sequence = $parts[0]->frame->sequence;
            $answer = PeerSourceInterestAnsweredDTO::forVersion('b', 2, []);
            $envelope = $this->assertMarkedAnswer($lines, $answer, $sequence);
            [$recipient] = $network->server('a')->rtSnapshotSessions();
            self::assertSame([[spl_object_id($recipient), $answer->toArray(), $sequence, 'before gap']], $effects->getArrayCopy());
            self::assertSame($envelope->sequence, $recipient->session->receivedThrough());
            $map = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($network->server('b'));
            $this->assertReport($map, 'a', [], []);
        } finally {
            $network->close();
            $loop->close();
        }
    }

    /**
     * The receiver takes the original control position on the replacement and releases it after the snapshot.
     *
     * @param bool $waiting Whether the snapshot named by the answer spans several parts
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAReplacementKeepsTheOriginalAnswerInItsPlace(bool $waiting): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $this->acknowledgeBootstrap($oldA, $oldB);
        $recipient = $oldB[0]->nodeSession();
        $reader = new ReaderRepairManager();
        $read = $this->readerTurn($b, $reader, $collection);
        $effects = $this->sourceAnswerEffects($reader, $collection);
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$a]);
        $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $name = $waiting ? str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES) : 'small';
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => $name], 's1' => ['id' => 's1', 'name' => $name]]);
        Hilos::$cluster->registerRtSyncSink($owner);
        PeerSourceInterestFrames::publish($a, [$collection], []);
        PeerSourceInterestFrames::publish($b, [$collection], []);
        $interest = PeerSourceInterestFrames::change([$collection], [], 2);
        self::assertEquals([$interest], $this->take($oldA));
        self::assertEquals([$interest], $this->relay($oldB, $oldA));
        $lines = $this->takeLines($oldA);
        $before = array_values(array_filter(array_map(PeerDTO::fromWire(...), $lines),
            static fn (PeerDTO $frame): bool => !$frame instanceof PeerSessionAckDTO));
        self::assertCount(2, $before);
        $firstPart = array_find($before, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $firstPart);
        $part = $firstPart->frame;
        self::assertSame(!$waiting, $part->final);
        $queue = new SplQueue();
        $binding = static function (Closure $delivery) use ($queue): void {
            $queue->enqueue($delivery(SignalDispatcherFixture::direct()));
        };
        $a->setSourceInterestDelivery($binding);
        $answer = PeerSourceInterestAnsweredDTO::forVersion('node-a', 2, []);
        $envelope = $this->assertMarkedAnswer($lines, $answer, $part->sequence);
        $new = $this->connect($a, $b, true, [PeerSourceInterestFrames::change([$collection], [], 2), ...$before], readAtB: $read);
        self::assertSame($recipient, $new[1][0]->nodeSession());
        self::assertSame($envelope->sequence, $recipient->session->receivedThrough(), 'The reader took the original control position');
        self::assertCount(0, $queue, 'The replacement does not repeat the interest');
        $a->removeSourceInterestDelivery($binding);
        self::assertSame([], $this->take($oldA), 'The replaced link writes nothing more');
        self::assertSame([], $this->take($new[0]), 'The snapshot waits for credit or is already complete');
        while (!$part->final) {
            self::assertCount(0, $effects, 'The admitted answer still waits for the snapshot');
            $part = $this->relayNextPart($new[0], $new[1], $part, $read);
        }
        self::assertSame([[spl_object_id($recipient), $answer->toArray(), $part->sequence, $name]], $effects->getArrayCopy());
        self::assertSame([], $this->take($new[0]), 'No second answer is written');
    }

    /**
     * The link is replaced while an accepted delta waits in the session's stream, alone or behind a
     * snapshot that is queued, cut, or one part in. The stream is the same one on the new link: the
     * snapshot goes on from where it stood, under its own position and cut, the interest answer sees
     * its published rows before the delta, and the delta outlives its source's ownership of the area.
     * The delta's wait ends with its own answer.
     *
     * @param ?int $stage Null for no snapshot, zero for queued, one for a consumed cut, two for a first part
     */
    #[TestWith([null])]
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function testAnAcceptedDeltaAndTheSnapshotAheadOfItGoOnAcrossAReplacement(?int $stage): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        $a->setRtSyncStreamWake(static function (): void {
        });
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $recipient = $oldB[0]->nodeSession();
        $reader = new ReaderRepairManager();
        $read = $this->readerTurn($b, $reader, $collection);
        $effects = $this->sourceAnswerEffects($reader, $collection);
        PeerSourceInterestFrames::publish($a, [$collection], []);
        PeerSourceInterestFrames::publish($b, [$collection], []);
        $interest = PeerSourceInterestFrames::change([$collection], [], 2);
        self::assertEquals([new PeerSessionAckDTO(4), $interest], $this->relay($oldA, $oldB));
        self::assertEquals([new PeerSessionAckDTO(5), $interest], $this->relay($oldB, $oldA));
        $this->assertControlPositions($oldA[0], 5, 5, 5);
        $this->assertControlPositions($oldB[0], 5, 5, 4);
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$a]);
        $agents = $owner->getAgentManagerDaemon();
        $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $rows = [];
        for ($index = 0; $index < 40; ++$index) {
            $rows['s' . $index] = ['id' => 's' . $index, 'name' => str_repeat('x', 1000)];
        }
        RtSnapshot::replace($collection, $rows);
        Hilos::$cluster->registerRtSyncSink($owner);
        self::assertEquals([new PeerSessionAckDTO(5)], $this->take($oldA), 'The old writer does not deliver this receipt');
        $stream = $oldA[0]->rtSyncStream();
        $answer = PeerSourceInterestAnsweredDTO::forVersion('node-a', 2, []);
        $before = [];
        if ($stage !== null) {
            $stream->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-a');
            $a->sendSourceInterestAnswered($oldA[0]->nodeSession(), 2, []);
            // Let the control take its own slot without granting a work pass to the snapshot.
            $lines = $this->takeLines($oldA);
            $this->assertMarkedAnswer($lines, $answer, 1);
            $before = array_map(PeerDTO::fromWire(...), $lines);
            self::assertEquals([$answer], $before);
        }
        if ($stage === 1) {
            self::assertTrue($stream->pump(new RtWorkBudget(128, 4096)));
        } elseif ($stage === 2) {
            while ($stream->pump(new RtWorkBudget())) {
            }
        }
        $first = $this->take($oldA);
        self::assertCount($stage === 2 ? 1 : 0, $first);
        if ($stage === 2) {
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $first[0]);
            self::assertFalse($first[0]->frame->final, 'Only the snapshot\'s head and first rows went out');
        }
        array_push($before, ...$first);
        self::assertTrue($agents->rtNodeSourceMap()->owns($collection));
        $a->broadcastRtSync(SignalTypeConstants::RT_SYNC_UPDATED, new SignalDTO(
            new SignalSource(SignalSource::RT), new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
            new SignalName(SignalConstants::RT_SYNC_UPDATED), new RtSyncUpdatedSignalData(
                $collection, 's0', ['name' => 'accepted'], 'accept-1', 'request-1', ['name' => 'previous'], 'emitter-1',
            ),
        ), partialOwner: true);
        $answered = false;
        $oldA[0]->nodeSession()->afterRtWritesAnswered(static function () use (&$answered): void {
            $answered = true;
        });
        $agents->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('owner'));
        RtSnapshot::replace($collection, []);
        self::assertFalse($agents->rtNodeSourceMap()->owns($collection), 'The accepted delta outlives this node\'s ownership');
        $queue = new SplQueue();
        $binding = static function (Closure $delivery) use ($queue): void {
            $queue->enqueue($delivery(SignalDispatcherFixture::direct()));
        };
        $a->setSourceInterestDelivery($binding);
        // The unconfirmed RT part replays; the reader also receipts the numbered answer while it waits on RT.
        $new = $this->connect($a, $b, true, $before, readAtB: $read);
        $positionWithAnswer = $stage === null ? 5 : 6;
        $this->assertControlPositions($new[0][0], 5, $positionWithAnswer, 5);
        $this->assertControlPositions($new[1][0], $positionWithAnswer, 5, 5);
        self::assertSame($stream, $new[0][0]->rtSyncStream(), 'The stream belongs to the session, not to its link');
        self::assertSame($recipient, $new[1][0]->nodeSession());
        self::assertCount(0, $effects, 'The original answer waits for the snapshot on the replacement');
        self::assertCount(0, $queue, 'The accepted interest remains with the session');
        $closed = [$oldA[0]->getSocket(), $oldB[0]->getSocket()];
        $oldA[0]->close();
        $oldB[0]->close();
        $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => !in_array($socket, $closed, true)));
        $isPart = static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO;
        $written = [];
        $receipts = [];
        while (true) {
            while ($stream->pump(new RtWorkBudget())) {
            }
            array_push($written, ...$this->relay($new[0], $new[1], $read));
            array_push($receipts, ...$this->take($new[1]));
            $parts = array_values(array_filter([...$before, ...$written], $isPart));
            $last = $parts[array_key_last($parts)]->frame;
            if ($last->final && ($stage === null || $last->sequence === 2)) {
                break;
            }
            if ($last->final) {
                self::assertTrue($stream->hasWritableFrame(), 'The delta follows the final snapshot part');
                continue;
            }
            $next = RtSyncStreamFrame::ack($last->streamId, $last->sequence, $last->part, RtSyncStreamStatus::Next);
            self::assertContainsEquals(new PeerRtSyncStreamDTO($next), $receipts);
            $stream->receive($next);
        }
        self::assertSame([$stream->streamId], array_values(array_unique(array_map(
            static fn (PeerRtSyncStreamDTO $part): string => $part->frame->streamId,
            $parts,
        ))), 'Every part is of the one stream of the session');
        $delta = array_pop($parts)->frame;
        self::assertSame([$stage === null ? 1 : 2, 0, true], [$delta->sequence, $delta->part, $delta->final]);
        $decoder = new RtSyncStreamDecoder();
        RtWorkDriver::runSynchronously($decoder->feed($delta->data));
        $operation = RtWorkDriver::runSynchronously(RtSyncStreamOperation::read($decoder->finish()));
        self::assertSame(
            [$collection, 's0', 'node-a', SignalTypeConstants::RT_SYNC_UPDATED, true, 'accept-1', 'request-1', 'emitter-1',
                ['name' => 'accepted'], ['name' => 'previous']],
            [$operation->collectionKey, $operation->stateId, $operation->originNodeId, $operation->signalType, $operation->partialOwner,
                $operation->origin, $operation->originRequestId, $operation->emitter, $operation->row->toNative(),
                $operation->previous?->toNative()],
        );
        if ($stage === null) {
            self::assertCount(1, $written, 'The delta alone');
        } else {
            self::assertSame(
                array_map(static fn (int $part): array => [1, $part], array_keys($parts)),
                array_map(static fn (PeerRtSyncStreamDTO $part): array => [$part->frame->sequence, $part->frame->part], $parts),
                'The snapshot keeps its position and goes on part by part, none of them cut twice',
            );
            self::assertTrue($parts[array_key_last($parts)]->frame->final);
            $snapshot = json_decode(implode('', array_map(static fn (PeerRtSyncStreamDTO $part): string => $part->frame->data, $parts)), true);
            self::assertSame(RtSyncStreamSnapshot::SIGNAL_TYPE, $snapshot[RtSyncStreamOperation::FIELD_SIGNAL_TYPE]);
            self::assertCount(count($rows), $snapshot[RtSyncStreamSnapshot::FIELD_ROWS],
                'The snapshot is the one queued before the replacement, not a fresh cut');
            self::assertSame([[spl_object_id($recipient), $answer->toArray(), 1, $rows['s0']['name']]], $effects->getArrayCopy(),
                'The interest answer sees the completed snapshot at position 1, before the delta at position 2');
            self::assertCount(count($parts) - count($first) + 1, $written, 'Only the remaining RT parts use the new writer');
        }

        $a->removeSourceInterestDelivery($binding);
        self::assertSame([], $this->take($new[0]), 'No replacement interest or answer is written');
        self::assertFalse($answered, 'The delta still waits for its own answer');
        if ($stage !== null) {
            $snapshotReceipt = RtSyncStreamFrame::ack($stream->streamId, 1, count($parts) - 1, RtSyncStreamStatus::Applied);
            self::assertContainsEquals(new PeerRtSyncStreamDTO($snapshotReceipt), $receipts);
            $stream->receive($snapshotReceipt);
            self::assertFalse($answered, 'The snapshot\'s answer is not the delta\'s');
        }
        $deltaReceipt = RtSyncStreamFrame::ack($stream->streamId, $delta->sequence, 0, RtSyncStreamStatus::Applied);
        self::assertContainsEquals(new PeerRtSyncStreamDTO($deltaReceipt), $receipts);
        $stream->receive($deltaReceipt);
        self::assertTrue($answered, 'The delta\'s own answer ends its wait, on whichever link it comes');
    }

    /**
     * The owner's snapshot the reader asked for is one part in when the link is replaced, with an
     * earlier snapshot still unconfirmed: both parts are written again among the session's own frames
     * in the order the old link wrote them, and the snapshot resumes from that part. The
     * admitted repair answer settles its wait once the reader applies the snapshot.
     */
    public function testARepairSnapshotBegunOnTheOldLinkGoesOnOnTheNewWriter(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $this->acknowledgeBootstrap($oldA, $oldB);
        $recipient = $oldB[0]->nodeSession();
        $reader = new ReaderRepairManager();
        $read = $this->readerTurn($b, $reader, $collection);
        $effects = $this->sourceAnswerEffects($reader, $collection);
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$a]);
        $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'small']]);
        Hilos::$cluster->registerRtSyncSink($owner);
        PeerSourceInterestFrames::publish($a, [$collection], []);
        PeerSourceInterestFrames::publish($b, [$collection], []);
        $interest = PeerSourceInterestFrames::change([$collection], [], 2);
        self::assertEquals([$interest], $this->take($oldA));
        self::assertEquals([$interest], $this->relay($oldB, $oldA));
        $firstLines = $this->takeLines($oldA);
        $first = array_values(array_filter(array_map(PeerDTO::fromWire(...), $firstLines),
            static fn (PeerDTO $frame): bool => !$frame instanceof PeerSessionAckDTO));
        self::assertCount(2, $first);
        $initial = array_find($first, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $initial);
        self::assertTrue($initial->frame->final);
        $answer = PeerSourceInterestAnsweredDTO::forVersion('node-a', 2, []);
        $this->assertMarkedAnswer($firstLines, $answer, $initial->frame->sequence);

        $name = str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES);
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => $name], 's1' => ['id' => 's1', 'name' => $name]]);
        $read(static fn () => $recipient->requestRtSnapshot($collection));
        $wait = $recipient->rtSnapshotRepair(1);
        self::assertNotNull($wait);
        $this->relay($oldB, $oldA);
        $repairLines = $this->takeLines($oldA);
        $asked = array_map(PeerDTO::fromWire(...), $repairLines);
        $part = array_find($asked, static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $part);
        self::assertFalse($part->frame->final, 'The snapshot asked for waits for its next part');
        $repair = PeerSourceInterestAnsweredDTO::forRepair('node-a', 1, false);
        $envelope = $this->assertMarkedAnswer($repairLines, $repair, $part->frame->sequence);
        self::assertSame(6, $envelope->acknowledged, 'The answer carries the receipt for the admitted repair');
        self::assertCount(2, $asked);
        $queue = new SplQueue();
        $binding = static function (Closure $delivery) use ($queue): void {
            $queue->enqueue($delivery(SignalDispatcherFixture::direct()));
        };
        $a->setSourceInterestDelivery($binding);
        $new = $this->connect($a, $b, true,
            [PeerSourceInterestFrames::change([$collection], [], 2), ...$first, ...$asked], readAtB: $read);
        self::assertSame($recipient, $new[1][0]->nodeSession());
        self::assertSame($envelope->sequence, $recipient->session->receivedThrough());
        self::assertCount(0, $queue, 'The replacement introduces no extra interest delivery');
        $a->removeSourceInterestDelivery($binding);

        $initialEffect = [spl_object_id($recipient), $answer->toArray(), $initial->frame->sequence, 'small'];
        self::assertSame([], $this->take($new[0]), 'The repair snapshot waits for credit');
        $part = $part->frame;
        while (!$part->final) {
            self::assertSame([$initialEffect], $effects->getArrayCopy());
            self::assertNull($wait->outcome, 'The admitted repair answer has yet to confirm the copy');
            $part = $this->relayNextPart($new[0], $new[1], $part, $read);
        }
        self::assertSame([$initialEffect, [spl_object_id($recipient), $repair->toArray(), $part->sequence, $name]], $effects->getArrayCopy());
        self::assertSame(PeerRtSnapshotOutcome::Answered, $wait->outcome);
        self::assertSame([], $this->take($new[0]), 'No second repair answer is sent');
    }

    /**
     * The owner reads the reader's request for one more snapshot on the old link, and its work waits in
     * the owner's FIFO while the link is replaced: the work finds the node's session the one it began
     * under. That session cuts the snapshot after the work ahead of it finishes, and the reader
     * settles the addressed repair after applying the snapshot.
     */
    public function testAnAcceptedRepairWaitsForItsSessionEvenAcrossAReplacement(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $this->acknowledgeBootstrap($oldA, $oldB);
        $recipient = $oldB[0]->nodeSession();
        $reader = new ReaderRepairManager();
        $read = $this->readerTurn($b, $reader, $collection);
        $effects = $this->sourceAnswerEffects($reader, $collection);
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$a]);
        $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'small']]);
        Hilos::$cluster->registerRtSyncSink($owner);
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($owner, $loop);
        $this->phase($owner, 'attachSignalDispatchEventLoop');
        $isPart = static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO;
        try {
            PeerSourceInterestFrames::publish($a, [$collection], []);
            PeerSourceInterestFrames::publish($b, [$collection], []);
            $interest = PeerSourceInterestFrames::change([$collection], [], 2);
            self::assertEquals([$interest], $this->take($oldA));
            self::assertEquals([$interest], $this->relay($oldB, $oldA));
            $this->drainManager($owner);
            $answer = PeerSourceInterestAnsweredDTO::forVersion('node-a', 2, []);
            $firstLines = $this->takeLines($oldA);
            $first = array_values(array_filter(array_map(PeerDTO::fromWire(...), $firstLines),
                static fn (PeerDTO $frame): bool => !$frame instanceof PeerSessionAckDTO));
            $handedOver = array_values(array_filter($first, $isPart));
            self::assertCount(2, $first);
            self::assertCount(1, $handedOver);
            $this->assertMarkedAnswer($firstLines, $answer, $handedOver[0]->frame->sequence);

            $busy = true;
            SignalDispatcherFixture::queue($owner, static function () use (&$busy): Generator {
                // Work of the FIFO ahead of the request's, still going when the link is replaced.
                while ($busy) {
                    yield;
                }
            });
            $read(static fn () => $recipient->requestRtSnapshot($collection));
            $wait = $recipient->rtSnapshotRepair(1);
            self::assertNotNull($wait);
            $this->relay($oldB, $oldA);
            self::assertEquals([new PeerSessionAckDTO(6)], $this->take($oldA), 'The work of the request waits in the FIFO');
            $new = $this->connect($a, $b, true, [PeerSourceInterestFrames::change([$collection], [], 2), ...$first], readAtB: $read);
            self::assertSame($recipient, $new[1][0]->nodeSession());
            self::assertSame([], $this->take($new[0]), 'The repair waits for the FIFO head');
            self::assertNull($wait->outcome);
            $initialEffect = [spl_object_id($recipient), $answer->toArray(), $handedOver[0]->frame->sequence, 'small'];
            self::assertSame([$initialEffect], $effects->getArrayCopy());
            $busy = false;
            $this->drainManager($owner);
            $lines = $this->takeLines($new[0]);
            $this->readLines($new[1], $lines, $read);
            $worked = array_map(PeerDTO::fromWire(...), $lines);
            $old = $this->take($oldA);
        } finally {
            $this->phase($owner, 'discardSignalDispatch');
            $loop->close();
        }

        self::assertSame([], array_filter($old, $isPart), 'Nothing of the request goes to the old link');
        self::assertCount(2, $worked);
        $asked = array_values(array_filter($worked, $isPart));
        self::assertCount(1, $asked, 'The same session is the request\'s route still: its snapshot goes to the new link');
        self::assertSame([$handedOver[0]->frame->streamId, $handedOver[0]->frame->sequence + 1],
            [$asked[0]->frame->streamId, $asked[0]->frame->sequence], 'By the stream the first snapshot went by');
        $decoder = new RtSyncStreamDecoder();
        RtWorkDriver::runSynchronously($decoder->feed($asked[0]->frame->data));
        self::assertSame($collection, RtWorkDriver::runSynchronously(RtSyncStreamSnapshot::read($decoder))->collectionKey);
        $repair = PeerSourceInterestAnsweredDTO::forRepair('node-a', 1, false);
        $envelope = $this->assertMarkedAnswer($lines, $repair, $asked[0]->frame->sequence);
        self::assertSame($envelope->sequence, $recipient->session->receivedThrough());
        self::assertSame(
            [$initialEffect, [spl_object_id($recipient), $repair->toArray(), $asked[0]->frame->sequence, 'small']],
            $effects->getArrayCopy(),
        );
        self::assertSame(PeerRtSnapshotOutcome::Answered, $wait->outcome);
    }

    public function testRepairsQueuedWithoutAWriterExpireIndependentlyAndOnlyTheLatestAnswerConfirms(): void
    {
        $rows = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $other = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $now = 10.0;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $network->addNode('a');
            $network->addNode('b', rtSnapshotNow: static function () use (&$now): float {
                return $now;
            });
            $a = $network->server('a');
            $b = $network->server('b');
            $reader = new ReaderRepairManager();
            $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce([$rows, $other], [], null);
            $network->within('b', static function () use ($reader, $b, $rows, $other): void {
                Hilos::$cluster->registerRtSyncSink($reader);
                PeerSourceInterestFrames::publish($b, [$rows, $other], []);
            });

            $first = $network->link('a', 'b');
            $network->run();
            [$session] = $b->rtSnapshotSessions();
            $first->cut();
            $network->run();
            self::assertNull($session->writer());
            $firstId = PeerRtSnapshotRequestDTO::FIRST_REPAIR_ID;
            $otherId = $firstId + 1;
            $network->within('b', static function () use ($session, $rows, $other): void {
                $session->requestRtSnapshot($rows);
                $session->requestRtSnapshot($other);
            });
            $initial = $session->rtSnapshotRepair($firstId);
            $second = $session->rtSnapshotRepair($otherId);
            self::assertSame($rows, $initial->collectionKey);
            self::assertSame($other, $second->collectionKey);
            self::assertSame(40.0, $initial->deadline);
            self::assertSame(40.0, $second->deadline);

            $now = 39.9;
            $resumed = $network->link('a', 'b');
            $network->run();
            self::assertSame([$session], $b->rtSnapshotSessions());
            self::assertNull($initial->outcome);
            self::assertNull($second->outcome);
            $requests = static fn (): array => array_values(array_filter(
                array_map(PeerDTO::fromWire(...), $resumed->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotRequestDTO,
            ));
            self::assertEquals([
                new PeerRtSnapshotRequestDTO('b', $rows, $firstId),
                new PeerRtSnapshotRequestDTO('b', $other, $otherId),
            ], $requests());

            $now = 40.0;
            $deadlines = new ReflectionProperty(PeerServer::class, 'rtSnapshotDeadlines')->getValue($b);
            $deadlines->bind($loop);
            $network->within('b', $loop->runOnce(...));
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $initial->outcome);
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $second->outcome);
            self::assertSame([], $reader->rtCopiesAvailableForQuery([$rows, $other]));
            self::assertCount(2, $requests(), 'Expiry does not enqueue a repair');

            $replacementId = $otherId + 1;
            $network->within('b', static fn () => $session->requestRtSnapshot($rows));
            $network->run();
            self::assertEquals(new PeerRtSnapshotRequestDTO('b', $rows, $replacementId), $requests()[2]);
            $replacement = $session->rtSnapshotRepair($replacementId);
            [$producer] = $a->rtSnapshotSessions();
            $network->within('a', static function () use ($a, $producer, $firstId, $otherId): void {
                $a->sendRtRepairAnswered($producer, $firstId, false);
                $a->sendRtRepairAnswered($producer, $otherId, false);
            });
            $network->run();
            self::assertSame([$other], $reader->rtCopiesAvailableForQuery([$rows, $other]));
            self::assertSame($replacement, $session->rtSnapshotRepair($replacementId));
            self::assertNull($replacement->outcome);

            $network->within('a', static fn () => $a->sendRtRepairAnswered($producer, $replacementId, true));
            $network->run();
            self::assertSame(PeerRtSnapshotOutcome::ProducerRefused, $replacement->outcome);
            self::assertNull($session->rtSnapshotRepair($replacementId));
            self::assertTrue($confirmation->isAwaited($rows));
            $network->within('b', static fn () => $session->requestRtSnapshot($rows));
            $network->run();
            $lastId = $replacementId + 1;
            self::assertEquals(new PeerRtSnapshotRequestDTO('b', $rows, $lastId), $requests()[3]);
            $network->within('a', static fn () => $a->sendRtRepairAnswered($producer, $lastId, false));
            $network->run();
            self::assertNull($session->rtSnapshotRepair($lastId));
            self::assertSame([$rows, $other], $reader->rtCopiesAvailableForQuery([$rows, $other]));
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $initial->outcome);
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $second->outcome);
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testAStableInterestFollowsAChangeOfFullOwnership(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $now = 10.0;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop, static function () use (&$now): float {
                return $now;
            });
            $agents = $reader->getAgentManagerDaemon();
            $confirmation = $agents->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce([$collection], [$collection], null);
            $pipe = $network->link('a', 'b');
            $network->run();
            $server = $network->server('b');
            [$session] = $server->rtSnapshotSessions();
            $network->within('b', fn () => $this->drainManager($reader));
            self::assertFalse($confirmation->admits($collection, 1, 1));
            $now = 40.0;
            new ReflectionProperty(PeerServer::class, 'rtSnapshotDeadlines')->getValue($server)->advance();

            $network->within('b', function () use ($agents, $reader, $collection): void {
                $this->phase($reader, 'attachRtOwnershipEventLoop');
                $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('local-owner', [$collection]));
                $this->phase($reader, 'dispatchRtOwnership');
            });
            self::assertTrue($confirmation->admits($collection, 2, 1));

            $network->within('a', static function () use ($network, $collection): void {
                $network->server('a')->announceRtClaims([new PeerRtClaimEntry('owner', 'owner', null, [$collection])]);
            });
            $network->run();
            $network->within('b', function () use ($reader, $agents, $server): void {
                $this->drainManager($reader);
                self::assertCount(1, $server->freshRtClaims('a'));
                $agents->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('local-owner'));
                $this->phase($reader, 'dispatchRtOwnership');
                $this->drainManager($reader);
            });
            $network->run();
            self::assertNull($session->rtSnapshotRepair(PeerRtSnapshotRequestDTO::FIRST_REPAIR_ID));
            self::assertFalse($confirmation->admits($collection, 3, 1));
            self::assertSame([], array_filter(
                array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotRequestDTO,
            ));

            $network->addNode('c');
            $network->link('c', 'b');
            $network->run();
            $new = array_find($server->rtSnapshotSessions(), static fn ($peer): bool => $peer->nodeId === 'c');
            self::assertNotNull($new);
            $network->within('b', function () use ($reader, $session, $collection, $confirmation, $new): void {
                $reader->noteSourceInterestAnswered($session, PeerSourceInterestAnsweredDTO::forVersion('a', 2, []));
                $this->drainManager($reader);
                self::assertFalse($confirmation->admits($collection, 4, 1));
                $reader->noteSourceInterestAnswered($new, PeerSourceInterestAnsweredDTO::forVersion('c', 2, []));
                $this->drainManager($reader);
                self::assertTrue($confirmation->admits($collection, 4, 1));
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testLocalClaimReleaseUsesTheChangeThatIntroducesTheCollection(bool $afterSlot, bool $partial): void
    {
        $rows = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $collection = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $agents = $reader->getAgentManagerDaemon();
            $gate = $reader->rtCopyConfirmation();
            $gate->awaitPeers(true);
            $pipe = $network->link('a', 'b');
            if ($partial) {
                $network->addNode('c');
                $network->link('c', 'b');
            }
            $network->run();
            $network->within('a', static function () use ($network, $collection, $partial): void {
                $network->server('a')->announceRtClaims([
                    new PeerRtClaimEntry('owner', 'owner', null, [$collection], $partial ? [$collection] : []),
                ]);
            });
            $network->run();
            $server = $network->server('b');
            [$session, $other] = $server->rtSnapshotSessions() + [1 => null];
            $network->within('b', function () use ($reader, $agents, $gate, $server, $rows, $collection, $afterSlot, $session, $other): void {
                $this->drainManager($reader);
                $this->phase($reader, 'attachRtOwnershipEventLoop');
                $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('local-owner', [$collection]));
                $this->phase($reader, 'dispatchRtOwnership');

                $walk = $server->captureBroadcastDelivery(static fn () => $server->announceSourceInterest(
                    new SourceInterestPicture([$rows, $collection], []),
                    static fn (?int $version) => $gate->announce([$rows, $collection], [], $version),
                    static fn (int $version) => $gate->addressed($version),
                ));
                if ($afterSlot) {
                    while ($walk->valid() && ($other === null || !$session->hasAdmittedRtInterest($collection, 3))) {
                        $walk->next();
                    }
                    self::assertTrue($session->hasAdmittedRtInterest($collection, 3));
                    self::assertFalse($other?->hasAdmittedRtInterest($collection, 3) ?? false);
                }
                $agents->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('local-owner'));
                $this->phase($reader, 'dispatchRtOwnership');
                self::assertFalse($gate->admits($collection, 9, 1));
                while ($walk->valid()) {
                    $walk->next();
                }
            });
            $network->run();
            $frames = array_values(array_filter(
                array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotRequestDTO
                    || $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::SourceInterest,
            ));
            self::assertEquals([PeerSourceInterestFrames::change([$rows, $collection], [], 3)], $frames);
            $answer = PeerSourceInterestAnsweredDTO::forVersion('a', 3, []);
            $network->within('b', function () use ($reader, $session, $answer, $other, $gate, $collection): void {
                $reader->noteSourceInterestAnswered($session, $answer);
                $this->drainManager($reader);
                if ($other !== null) {
                    self::assertFalse($gate->admits($collection, 9, 1));
                    $reader->noteSourceInterestAnswered($other, PeerSourceInterestAnsweredDTO::forVersion($other->nodeId, $answer->version, []));
                    $this->drainManager($reader);
                }
            });
            self::assertTrue($gate->admits($collection, 9, 1));
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAFreshClaimantsInitialPictureConfirmsTheCopyAfterLocalRelease(bool $addressing): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $probe = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $picture = [$collection];
        if ($addressing) {
            $picture[] = $probe;
            foreach (range(1, 1024) as $number) {
                $picture[] = 'copy-' . $number;
            }
        }
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $agents = $reader->getAgentManagerDaemon();
            $confirmation = $agents->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $network->within('b', function () use ($reader, $agents, $collection): void {
                $this->phase($reader, 'attachRtOwnershipEventLoop');
                $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('local-owner', [$collection]));
                $this->phase($reader, 'dispatchRtOwnership');
            });
            self::assertTrue($confirmation->admits($collection, 1, 1));
            if ($addressing) {
                $confirmation->announce([$collection, $probe], [$probe], null);
                $network->within('b', static fn () => PeerSourceInterestFrames::publish($network->server('b'), $picture, []));
            }

            $network->within('a', static function () use ($network, $collection): void {
                $network->server('a')->announceRtClaims([new PeerRtClaimEntry('owner', 'owner', null, [$collection])]);
            });
            $pipe = $network->link('a', 'b');
            $network->run();
            $server = $network->server('b');
            [$session] = $server->rtSnapshotSessions();
            $network->within('b', function () use ($reader, $agents, $server, $session, $addressing, $probe, $confirmation): void {
                if ($addressing) {
                    $incomplete = new ReflectionProperty($confirmation, 'incomplete');
                    for ($portion = 0; $portion < 16 && !isset($incomplete->getValue($confirmation)[$probe][$session]); ++$portion) {
                        $this->phase($reader, 'dispatchSignals');
                    }
                    self::assertNotNull($incomplete->getValue($confirmation)[$probe][$session] ?? null,
                        'The pilot collection follows the locally owned one');
                    self::assertFalse($server->hasAdmittedSourceInterest($session), 'The rest of the picture is still being addressed');
                }
                $agents->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('local-owner'));
                $this->phase($reader, 'dispatchRtOwnership');
            });
            self::assertFalse($confirmation->admits($collection, 2, 1), 'Addressing holds the first worker snapshot');

            $network->within('b', fn () => $this->drainManager($reader));
            $network->run();
            self::assertCount(1, $server->freshRtClaims('a'));
            $initial = [];
            foreach ($pipe->deliveredFrames('b') as $wire) {
                $frame = PeerDTO::fromWire($wire);
                if ($frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::SourceInterest
                    || $frame instanceof PeerRtSnapshotRequestDTO) {
                    $initial[] = $frame;
                }
            }
            $version = $addressing ? 3 : 2;
            self::assertEquals([PeerSourceInterestFrames::snapshot($picture, [], $version)], $initial);
            self::assertFalse($confirmation->admits($collection, 2, 1), 'The admitted picture owes an answer');
            $network->within('b', function () use ($reader, $session, $version): void {
                $reader->noteSourceInterestAnswered($session, PeerSourceInterestAnsweredDTO::forVersion('a', $version, []));
                $this->drainManager($reader);
            });
            self::assertTrue($confirmation->admits($collection, 2, 1));
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    #[TestWith([true, 1])]
    #[TestWith([true, 2])]
    public function testSessionEndFreezesReplicasBeforeTheWaitingWorkerSnapshotDuringARegistryRefusal(
        bool $hasRows, int $refusedVisits = 0,
    ): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce([$collection], [$collection], null);
            $pipe = $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($reader));
            $pool = new DaemonManagerRtSyncPeerTestWorkerServer();
            $worker = $pool->addWorker();
            $follower = $refusedVisits > 0 ? $pool->addWorker($worker->getWorkerIndex() + 1) : null;
            $duringFreeze = new PendingPageDelivery('third-browser', 'room', 'during-freeze', [], 'owner', 'a');
            $network->within('b', function () use ($reader, $pool, $worker, $collection, $hasRows, $follower, $refusedVisits, $duringFreeze): void {
                $reader->registerServer($pool);
                $agents = $reader->getAgentManagerDaemon();
                new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue($worker, $agents);
                new ReflectionMethod(WorkerClient::class, 'handleWorkerSourceInterestMessage')
                    ->invoke($worker, new WorkerSourceInterestDTO([$collection], [], 1));
                $worker->beforeFreeze = static function () use ($reader, $refusedVisits, $duringFreeze): void {
                    static $visits = 0;
                    if ($visits === 0) {
                        SignalDispatcherFixture::owner($reader)->recordPendingPageDelivery($duringFreeze);
                    }
                    if (++$visits <= $refusedVisits) {
                        throw new LogicException('The worker cut could not take the freeze');
                    }
                };
                if ($hasRows) {
                    $reader->applyRemoteRtSync('a', SignalTypeConstants::RT_SYNC_CREATED, new SignalDTO(
                        new SignalSource(SignalSource::RT),
                        new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                        new SignalName(SignalConstants::RT_SYNC_CREATED),
                        new RtSyncCreatedSignalData($collection, 'x', ['id' => 'x', 'name' => 'Ada']),
                    ));
                    $this->drainManager($reader);
                    self::assertArrayHasKey('x', RtSnapshot::rows($collection));
                }
                self::assertSame([], $worker->snapshotAnnouncements());
                self::assertNull(RtStaleness::staleSince($collection, 'x'));
                if ($follower !== null) {
                    $agents->handleSourceInterest(new WorkerSourceInterestDTO([$collection], [], 1), $follower->getWorkerIndex());
                }
                $pool->forgetFrames();
            });
            $pipe->cut();
            $network->run();
            $network->within('b', function () use (
                $network, $reader, $worker, $collection, $hasRows, $confirmation, $follower, $refusedVisits, $duringFreeze,
            ): void {
                $dispatcher = SignalDispatcherFixture::owner($reader);
                $pending = new PendingPageDelivery('browser', 'room', 'before-loss', [], 'owner', 'a');
                $dispatcher->recordPendingPageDelivery($pending);
                // Membership configuration can refuse while the already registered RT sink is still available.
                putenv('CLUSTER_ENABLED=false');
                try {
                    $network->outlast('b', 'a');
                } finally {
                    putenv('CLUSTER_ENABLED=true');
                }
                $later = new PendingPageDelivery('another-browser', 'room', 'after-loss', [], 'owner', 'a');
                $dispatcher->recordPendingPageDelivery($later);
                self::assertSame($pending, $dispatcher->pendingPageIndex()->get($pending->acceptKey, $pending->deliveryId));
                $this->drainManager($reader);
                if ($follower !== null) {
                    self::assertSame([$collection], $follower->frozenCollections());
                }
                if ($refusedVisits === 2) {
                    gc_collect_cycles();
                    self::assertNotNull(RtStaleness::staleSince($collection, 'x'));
                    self::assertSame([], $worker->frozenCollections());
                    self::assertSame([], $worker->snapshotAnnouncements());
                    self::assertSame([], $follower->snapshotAnnouncements());
                    self::assertTrue($confirmation->isAwaited($collection));
                    self::assertSame($pending, $dispatcher->pendingPageIndex()->get($pending->acceptKey, $pending->deliveryId));
                    self::assertSame([], $network->server('b')->rtSnapshotSessions());
                    return;
                }
                self::assertNull($dispatcher->pendingPageIndex()->get($pending->acceptKey, $pending->deliveryId));
                self::assertSame($later, $dispatcher->pendingPageIndex()->get($later->acceptKey, $later->deliveryId));
                if ($hasRows) {
                    self::assertSame($duringFreeze, $dispatcher->pendingPageIndex()->get($duringFreeze->acceptKey, $duringFreeze->deliveryId));
                    self::assertNotNull(RtStaleness::staleSince($collection, 'x'));
                    self::assertSame([$collection], $worker->frozenCollections());
                    $sent = new ReflectionProperty($worker, 'written')->getValue($worker);
                    self::assertSame(WorkerConstants::MESSAGE_RT_STALENESS, json_decode($sent[0], true)[WorkerDTO::TYPE]);
                }
                self::assertSame([1], $worker->snapshotAnnouncements());
                self::assertSame([[$worker::SNAPSHOT, $hasRows ? ['x'] : []]], $worker->streamed());
                self::assertFalse($confirmation->isAwaited($collection));
                self::assertSame([], $network->server('b')->rtSnapshotSessions());
            });
        } finally {
            $network->close();
            RtStaleness::clear($collection, ['x']);
            RtStaleness::clear(StateHilosClusterNode::RT_COLLECTION, ['a']);
            $loop->close();
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testAnUnfinishedReplicaFreezeHoldsNewCutsAndOnlyTheOriginalPageAttempts(bool $replaceWorker, bool $membership): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $independent = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        $now = 10.0;
        try {
            $reader = $this->scriptedReader($network, $loop, static function () use (&$now): float {
                return $now;
            });
            $confirmation = $reader->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce([$collection, $independent], [$collection], null);
            $b = $network->server('b');
            $original = $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($reader));
            [$ended] = $b->rtSnapshotSessions();
            $pool = new DaemonManagerRtSyncPeerTestWorkerServer();
            $worker = $pool->addWorker();
            $healthy = $pool->addWorker($worker->getWorkerIndex() + 1);
            $pending = new PendingPageDelivery('browser', 'room', 'before-loss', [], 'owner', 'a', handoff: true);
            $pending->awaitsRecovery = !$membership;
            $later = new PendingPageDelivery('another-browser', 'room', 'after-loss', [], 'owner', 'a', handoff: true);
            $later->awaitsRecovery = true;
            $dispatcher = SignalDispatcherFixture::owner($reader);
            $refuseFreeze = true;
            [$lossAt, $oldWait] = $network->within('b', function () use (
                $network, $original, $reader, $confirmation, $ended, $pool, $worker, $healthy, $dispatcher, $pending, $collection,
                $replaceWorker, $membership, &$refuseFreeze,
            ): array {
                Hilos::$cluster->registerClientSignalSink($reader);
                if ($membership) {
                    Hilos::$cluster->registerMembershipObserver($reader);
                }
                $placement = $this->createStub(WorkerPlacement::class);
                $placement->method('locate')->willReturn(AgentLocation::onNode('a'));
                Hilos::$cluster->registerWorkerPlacement($placement);
                $locations = $this->createStub(ClientLocation::class);
                $locations->method('nodeFor')->willReturn('a');
                Hilos::$cluster->registerClientLocation($locations);
                $reader->registerServer($pool);
                $reader->applyRemoteRtSync('a', SignalTypeConstants::RT_SYNC_CREATED, new SignalDTO(
                    new SignalSource(SignalSource::RT),
                    new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                    new SignalName(SignalConstants::RT_SYNC_CREATED),
                    new RtSyncCreatedSignalData($collection, 'x', ['id' => 'x', 'name' => 'Ada']),
                ));
                $version = $ended->sourceInterestAttempt()?->version;
                self::assertNotNull($version);
                $reader->noteSourceInterestAnswered($ended, PeerSourceInterestAnsweredDTO::forVersion('a', $version, []));
                $this->drainManager($reader);
                self::assertFalse($confirmation->isAwaited($collection));
                $cut = SignalDispatcherFixture::queue($reader, static function (): Generator {
                    yield;
                });
                $this->reportFreezeTestInterest($reader, $worker, $collection, 1, $cut);
                $reader->getAgentManagerDaemon()->handleSourceInterest(
                    new WorkerSourceInterestDTO([$collection], [], 1), $healthy->getWorkerIndex(),
                );
                $worker->beforeFreeze = static function () use (&$refuseFreeze): void {
                    if ($refuseFreeze) {
                        throw new LogicException('The worker cut could not take the freeze');
                    }
                };
                self::assertSame([], $worker->snapshotAnnouncements());
                $dispatcher->recordPendingPageDelivery($pending);
                $oldWait = null;
                if ($replaceWorker) {
                    $oldWait = $ended->startRtSnapshotWait($collection, repairId: 1);
                    $confirmation->reopen($ended, $oldWait);
                    $confirmation->beginInitialAddress($ended);
                }
                $original->cut();
                $network->run();
                $network->outlast('b', 'a');
                return [$ended->rtReplicaLossAt, $oldWait];
            });
            $now = 41.0;
            $newReader = $pool->addWorker($healthy->getWorkerIndex() + 1);
            $network->within('b', function () use ($reader, $loop, $worker, $newReader, $confirmation, $collection, $independent, $lossAt): void {
                $this->reportFreezeTestInterest($reader, $newReader, $collection, 7);
                self::assertTrue($confirmation->isAwaited($collection), 'A confirmed copy still owes the original worker freeze');
                self::assertTrue($confirmation->isRead($independent));
                self::assertTrue($confirmation->isAwaited($independent));
                $this->drainManager($reader, refreshRtShare: true);
                self::assertFalse($confirmation->isAwaited($independent));
                self::assertTrue($confirmation->isAwaited($collection));
                self::assertSame($lossAt, RtStaleness::staleSince($collection, 'x'));
                $timer = $this->fireReplicaFreezeRetry($reader, $loop);
                self::assertNotNull($timer->getDeadline(), 'A continuing refusal parks on the timer');
                self::assertSame([1], $worker->snapshotAnnouncements());
                self::assertSame([['x' => $lossAt]], $worker->snapshotStaleness);
                self::assertSame([], $worker->frozenCollections());
                self::assertSame([], $newReader->snapshotAnnouncements());
            });

            $network->outlast('a', 'b');
            $dispatcher->recordPendingPageDelivery($later);
            $next = $network->link('a', 'b');
            $network->run();
            $current = $network->within('b', function () use (
                $reader, $b, $ended, $collection, $confirmation, $dispatcher, $pending, $later, $replaceWorker,
            ): PeerNodeSession {
                [$current] = $b->rtSnapshotSessions();
                self::assertNotSame($ended, $current);
                self::assertTrue($b->hasActiveLinkToNode('a'));
                $this->drainManager($reader);
                if (!$replaceWorker) {
                    $this->confirmFreezeTestInterest($reader, $current);
                }
                self::assertTrue($confirmation->isAwaited($collection));
                self::assertSame($pending, $dispatcher->pendingPageIndex()->get($pending->acceptKey, $pending->deliveryId));
                self::assertNull($dispatcher->pendingPageIndex()->get($later->acceptKey, $later->deliveryId));
                return $current;
            });
            $network->run();
            self::assertSame([$later->deliveryId], $this->recoveredPageAttempts($next));
            $next->cut();
            $network->run();
            $rebound = new PendingPageDelivery('another-browser', 'room', 'during-rebind', [], 'owner', 'a', handoff: true);
            $rebound->awaitsRecovery = true;
            $dispatcher->recordPendingPageDelivery($rebound);
            $resumed = $network->link('a', 'b');
            $network->run();
            $network->within('b', function () use (
                $reader, $loop, $pool, $worker, $healthy, $newReader, $confirmation, $collection, $dispatcher, $pending, $rebound,
                $replaceWorker, $lossAt, $oldWait, $current, &$refuseFreeze,
            ): void {
                $this->drainManager($reader);
                self::assertSame($pending, $dispatcher->pendingPageIndex()->get($pending->acceptKey, $pending->deliveryId));
                self::assertNull($dispatcher->pendingPageIndex()->get($rebound->acceptKey, $rebound->deliveryId));
                $currentWorker = $worker;
                if ($replaceWorker) {
                    $pool->removeClient($worker);
                    $currentWorker = $pool->addWorker($worker->getWorkerIndex());
                    $this->reportFreezeTestInterest($reader, $currentWorker, $collection, 8);
                    $reader->getAgentManagerDaemon()->releaseReaderInterestOfWorker($worker->getWorkerIndex(), $worker);
                }
                $refuseFreeze = false;
                $timer = $this->fireReplicaFreezeRetry($reader, $loop);
                if ($oldWait !== null) {
                    self::assertSame(PeerRtSnapshotOutcome::SessionEnded, $oldWait->outcome);
                    self::assertTrue($confirmation->isAwaited($collection), 'The new generation still owes its own answer');
                    self::assertSame([], $currentWorker->snapshotAnnouncements());
                    $this->confirmFreezeTestInterest($reader, $current);
                }
                self::assertFalse($confirmation->isAwaited($collection));
                self::assertNull($dispatcher->pendingPageIndex()->get($pending->acceptKey, $pending->deliveryId));
                self::assertSame([$collection], $healthy->frozenCollections());
                self::assertSame($replaceWorker ? [] : [$collection], $worker->frozenCollections());
                self::assertSame([7], $newReader->snapshotAnnouncements());
                self::assertSame($replaceWorker ? [8] : [1], $currentWorker->snapshotAnnouncements());
                self::assertSame(['x' => $lossAt], $currentWorker->snapshotStaleness[0]);
                if ($replaceWorker) {
                    self::assertSame([1], $worker->snapshotAnnouncements());
                }
                self::assertNull($timer->getDeadline());
            });
            $network->run();
            self::assertSame([$rebound->deliveryId, $pending->deliveryId], $this->recoveredPageAttempts($resumed));
        } finally {
            $network->close();
            RtStaleness::clear($collection, ['x']);
            RtStaleness::clear(StateHilosClusterNode::RT_COLLECTION, ['a']);
            $loop->close();
        }
    }

    #[TestWith(['live'])]
    #[TestWith(['credit'])]
    #[TestWith(['departed'])]
    #[TestWith(['replaced'])]
    #[TestWith(['loop detached'])]
    #[TestWith(['rearm'])]
    public function testAnUnarmedReplicaFreezeRetryWaitsForItsWorker(string $workerState): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $original = $network->link('a', 'b');
            $network->run();
            [$ended] = $network->server('b')->rtSnapshotSessions();
            $network->within('b', function () use ($reader, $network, $loop, $original, $ended, $collection, $workerState): void {
                $pool = new DaemonManagerRtSyncPeerTestWorkerServer();
                $reader->registerServer($pool);
                $worker = $pool->addWorker();
                $this->reportFreezeTestInterest($reader, $worker, $collection, 1);
                $reader->applyRemoteRtSync('a', SignalTypeConstants::RT_SYNC_CREATED, new SignalDTO(
                    new SignalSource(SignalSource::RT),
                    new SignalType(SignalTypeConstants::RT_SYNC_CREATED),
                    new SignalName(SignalConstants::RT_SYNC_CREATED),
                    new RtSyncCreatedSignalData($collection, 'x', ['id' => 'x', 'name' => 'Ada']),
                ));
                $this->drainManager($reader, refreshRtShare: true);
                $visits = 0;
                $refuse = true;
                $worker->beforeFreeze = static function () use (&$visits, &$refuse): void {
                    ++$visits;
                    if ($refuse) {
                        throw new LogicException('The worker cut could not take the freeze');
                    }
                };
                $original->cut();
                $network->run();
                $end = static fn () => $network->outlast('b', 'a');
                if ($workerState === 'rearm') {
                    $end();
                } else {
                    $this->withUnavailableNativeTimers($loop, $end);
                }
                self::assertSame(2, $visits);
                $timer = new ReflectionProperty(DaemonManager::class, 'rtReplicaFreezeTimer')->getValue($reader);
                self::assertInstanceOf(EventLoopTimer::class, $timer);
                if ($workerState === 'rearm') {
                    self::assertNotNull($timer->getDeadline());
                    $timer->armAt(0.0);
                    $loop->tick();
                    $this->withUnavailableNativeTimers($loop, function () use ($reader): void {
                        $this->drainManager($reader, refreshRtShare: true);
                    });
                    self::assertSame(3, $visits);
                }
                self::assertNull($timer->getDeadline());
                if ($workerState === 'loop detached') {
                    $ready = new ReflectionProperty(DaemonManager::class, 'rtReplicaFreezeWake')->getValue($reader);
                    self::assertInstanceOf(ReadyWork::class, $ready);
                    $this->phase($reader, 'detachSignalDispatchEventLoop');
                    self::assertTrue($ready->isClosed());
                    $loop->tick();
                    $this->drainManager($reader, refreshRtShare: true);
                    self::assertSame(2, $visits);
                    self::assertFalse($ended->rtReplicasFrozen);
                    return;
                }
                $refuse = !in_array($workerState, ['live', 'rearm'], true);
                for ($pass = 0; $pass < 4; ++$pass) {
                    $loop->tick();
                    $this->withUnavailableNativeTimers($loop, function () use ($reader): void {
                        $this->drainManager($reader, refreshRtShare: true);
                    });
                }
                self::assertSame($workerState === 'rearm' ? 4 : 3, $visits, 'An unarmed timer leaves one runnable fallback pass');
                self::assertNull($timer->getDeadline());
                if ($workerState === 'credit') {
                    self::assertFalse($ended->rtReplicasFrozen);
                    $refuse = false;
                    $reader->wakeRtSyncStream($worker->rtSyncStream());
                    $loop->tick();
                    $this->drainManager($reader, refreshRtShare: true);
                    self::assertSame(4, $visits);
                } elseif ($refuse) {
                    self::assertFalse($ended->rtReplicasFrozen);
                    new ReflectionProperty(AbstractClient::class, 'transport')
                        ->setValue($worker, $this->createStub(SocketTransportInterface::class));
                    $pool->dropClient($worker);
                    $replacement = $workerState === 'replaced' ? $pool->addWorker($worker->getWorkerIndex()) : null;
                    $loop->tick();
                    $this->drainManager($reader, refreshRtShare: true);
                    self::assertSame(3, $visits);
                    self::assertSame([], $replacement?->frozenCollections() ?? []);
                }
                self::assertTrue($ended->rtReplicasFrozen);
            });
        } finally {
            $network->close();
            RtStaleness::clear($collection, ['x']);
            RtStaleness::clear(StateHilosClusterNode::RT_COLLECTION, ['a']);
            $loop->close();
        }
    }

    /**
     * The timer allocation goes to an unavailable native base. Ready work always polls its original live base.
     *
     * @param EventLoop $loop Master loop whose next timer arm should fail
     * @param Closure(): void $work Portions that may arm timers without polling the base
     */
    private function withUnavailableNativeTimers(EventLoop $loop, Closure $work): void
    {
        $base = new ReflectionProperty(EventLoop::class, 'base');
        $original = $loop->getEventBase();
        $unavailable = new EventBase();
        $unavailable->free();
        $base->setValue($loop, $unavailable);
        set_error_handler(static function (int $level, string $message): bool {
            if (str_contains($message, 'event has no event_base set') || str_contains($message, 'Failed deletting event')) {
                return true;
            }
            throw new RuntimeException($message);
        });
        try {
            $work();
        } finally {
            restore_error_handler();
            $base->setValue($loop, $original);
        }
    }

    /**
     * @param ReaderRepairManager $reader Master taking the original worker freeze forward
     * @param EventLoop $loop Native loop owning the retry wake
     * @return EventLoopTimer Timer whose next deadline is observable after the pass
     */
    private function fireReplicaFreezeRetry(ReaderRepairManager $reader, EventLoop $loop): EventLoopTimer
    {
        $timer = new ReflectionProperty(DaemonManager::class, 'rtReplicaFreezeTimer')->getValue($reader);
        self::assertInstanceOf(EventLoopTimer::class, $timer);
        $timer->armAt(0.0);
        $loop->runOnce();
        $this->drainManager($reader, refreshRtShare: true);
        return $timer;
    }

    /**
     * @param ReaderRepairManager $reader Master that owes the workers a first snapshot
     * @param PeerNodeSession $session Live peer whose initial version was just addressed
     */
    private function confirmFreezeTestInterest(ReaderRepairManager $reader, PeerNodeSession $session): void
    {
        $version = $session->sourceInterestAttempt()?->version;
        self::assertNotNull($version);
        $reader->noteSourceInterestAnswered($session, PeerSourceInterestAnsweredDTO::forVersion('a', $version, []));
        $this->drainManager($reader, refreshRtShare: true);
    }

    /**
     * @param ScriptedPeerPipe $pipe Physical writer carrying the peer recovery control
     * @return list<string> Exact page tokens for which that writer delivered recovery
     */
    private function recoveredPageAttempts(ScriptedPeerPipe $pipe): array
    {
        $recovered = [];
        foreach ($pipe->deliveredFrames('b') as $wire) {
            $frame = PeerDTO::fromWire($wire);
            if ($frame instanceof PeerClientSignalDTO && $frame->pageRecoveryDeliveryId !== null) {
                $recovered[] = $frame->pageRecoveryDeliveryId;
            }
        }
        return $recovered;
    }

    /**
     * @param ReaderRepairManager $reader Master receiving a real worker interest report
     * @param WorkerClient $worker The report's physical connection
     * @param string $collection Collection it will read
     * @param int $announcement Position of the report on that connection
     * @param ?SignalDispatch $cut When set, the first cut waits for the scheduled stream pump
     */
    private function reportFreezeTestInterest(
        ReaderRepairManager $reader, WorkerClient $worker, string $collection, int $announcement, ?SignalDispatch $cut = null,
    ): void {
        $worker->setRtSyncStreamWake(static fn (RtSyncStreamChannel $channel, ?SignalDispatch $origin) =>
            $reader->wakeRtSyncStream($channel, $origin ?? $cut));
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue($worker, $reader->getAgentManagerDaemon());
        new ReflectionMethod(WorkerClient::class, 'handleWorkerSourceInterestMessage')
            ->invoke($worker, new WorkerSourceInterestDTO([$collection], [], $announcement));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReaderRetirementKeepsTheNextWorkerSubscriptionAtTheSameIndex(bool $replacement): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $agents = $reader->getAgentManagerDaemon();
            $confirmation = $reader->rtCopyConfirmation();
            $pool = new DaemonManagerRtSyncPeerTestWorkerServer();
            $oldWorker = $pool->addWorker();
            $worker = $replacement ? $pool->addWorker() : $oldWorker;
            $network->within('b', function () use ($reader, $confirmation, $agents, $pool, $oldWorker, $worker, $collection, $replacement): void {
                $reader->registerServer($pool);
                $report = new ReflectionMethod(WorkerClient::class, 'handleWorkerSourceInterestMessage');
                $manager = new ReflectionProperty(WorkerClient::class, 'agentManager');
                $manager->setValue($oldWorker, $agents);
                $manager->setValue($worker, $agents);
                $confirmation->awaitPeers(true);
                $confirmation->announce([], [], null);
                $confirmation->announce([$collection], [$collection], 2);
                $oldReading = $confirmation->readInterest($collection);
                $report->invoke($oldWorker, new WorkerSourceInterestDTO([$collection], [], 7));
                $removed = $confirmation->prepareAnnouncement([], []);
                $removed->valid();
                ($removed->getReturn())(3, false);

                if (!$replacement) {
                    $report->invoke($worker, new WorkerSourceInterestDTO([], [], 8));
                }
                $newReport = $replacement ? 1 : 9;
                $report->invoke($worker, new WorkerSourceInterestDTO([$collection], [], $newReport));
                if ($replacement) {
                    $agents->releaseReaderInterestOfWorker($oldWorker->getWorkerIndex(), $oldWorker);
                }
                foreach ($confirmation->retireReading($collection, $oldReading) as $_) {
                }
                $confirmation->announce([$collection], [], null);
                $ready = new ReflectionMethod(DaemonManager::class, 'sendConfirmedRtCopies');
                $ready->invoke($reader, [$collection, $collection]);
                $this->drainManager($reader);
                self::assertSame([$newReport], $worker->snapshotAnnouncements());
                if ($replacement) {
                    self::assertSame([], $oldWorker->snapshotAnnouncements());
                }
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testAMultipartInterestAnswerCanFinishAfterItsDeadlineAndWriterChange(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $now = 10.0;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop, static function () use (&$now): float {
                return $now;
            });
            $effects = $this->sourceAnswerEffects($reader, $collection, 'first');
            $a = $network->server('a');
            $b = $network->server('b');
            $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce([], [], null);
            $network->within('b', static fn () => PeerSourceInterestFrames::publish($b, [], []));
            $first = $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($reader));
            $network->run();
            [$held] = $b->rtSnapshotSessions();
            $version = null;
            $network->within('b', static function () use ($b, $confirmation, $collection, &$version): void {
                $b->announceSourceInterest(
                    new SourceInterestPicture([$collection], []),
                    static function (?int $number) use ($confirmation, $collection, &$version): void {
                        $version = $number;
                        $confirmation->announce([$collection], [$collection], $number);
                    },
                    static fn (int $number) => $confirmation->addressed($number),
                );
            });
            $network->run();
            self::assertIsInt($version);
            self::assertTrue($confirmation->isAwaited($collection));
            self::assertFalse(array_any($first->deliveredFrames('a'),
                static fn (string $wire): bool => PeerDTO::fromWire($wire) instanceof PeerSourceInterestAnsweredDTO));

            $opened = false;
            $reader->staging = static function () use (&$opened): void {
                $opened = true;
            };
            $first->hold('b');
            $network->within('a', static function () use ($a, $collection, $version): void {
                $rows = ['first' => ['id' => 'first', 'name' => 'The first row']];
                for ($row = 0; $row < 16; ++$row) {
                    $rows['row-' . $row] = ['id' => 'row-' . $row, 'name' => str_repeat('x', 2048)];
                }
                RtSnapshot::replace($collection, $rows);
                [$session] = $a->rtSnapshotSessions();
                $a->streamRtSnapshotToSession($session, $collection, RtSnapshotScope::whole(), false);
                $a->sendSourceInterestAnswered($session, $version, []);
            });
            for ($round = 0; $round < 16 && !$opened; ++$round) {
                $network->run();
                $network->within('b', fn () => $this->drainManager($reader, refreshRtShare: true));
            }
            self::assertTrue($opened, 'The incoming snapshot is still staging when its writer goes away');
            $lines = $first->deliveredFrames('a');
            $part = array_find(array_map(PeerDTO::fromWire(...), $lines),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO && $frame->frame->isPart());
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $part);
            self::assertFalse($part->frame->final);
            $sequence = $part->frame->sequence;
            $answer = PeerSourceInterestAnsweredDTO::forVersion('a', $version, []);
            $envelope = $this->assertMarkedAnswer($lines, $answer, $sequence);
            self::assertSame($envelope->sequence, $held->session->receivedThrough());
            self::assertCount(0, $effects, 'The reader took the answer without yet applying it');
            $first->cut();
            $network->run();
            self::assertNull($held->writer());
            $incomplete = new ReflectionProperty($confirmation, 'incomplete')->getValue($confirmation);
            $wait = $incomplete[$collection][$held];
            $now = 40.0;
            $deadlines = new ReflectionProperty(PeerServer::class, 'rtSnapshotDeadlines')->getValue($b);
            $deadlines->bind($loop);
            $network->within('b', $loop->runOnce(...));
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $wait->outcome);
            self::assertFalse($confirmation->admits($collection, 9, 1));
            self::assertCount(0, $effects);
            $network->within('b', static fn () => self::assertSame([], RtSnapshot::rows($collection)));

            $next = $network->link('a', 'b');
            for ($round = 0; $round < 16 && $confirmation->isAwaited($collection); ++$round) {
                $network->run();
                $network->within('b', fn () => $this->drainManager($reader, refreshRtShare: true));
            }
            self::assertSame([$held], $b->rtSnapshotSessions());
            self::assertFalse($confirmation->isAwaited($collection));
            self::assertTrue($confirmation->admits($collection, 10, 1));
            self::assertSame(PeerRtSnapshotOutcome::TimedOut, $wait->outcome);
            $network->within('b', static fn () => self::assertCount(17, RtSnapshot::rows($collection)));
            self::assertSame([[spl_object_id($held), $answer->toArray(), $sequence, 'The first row']], $effects->getArrayCopy());
            self::assertFalse(array_any($next->deliveredFrames('a'),
                static fn (string $wire): bool => PeerDTO::fromWire($wire) instanceof PeerSourceInterestAnsweredDTO),
                'The handshake acknowledges the original answer, so the new writer only resumes RT');
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testInitialAddressingAndItsAnswerAdvanceInSourceFifoPortions(): void
    {
        $collections = array_map(static fn (int $number): string => 'copy-' . $number, range(1, 1024));
        $last = $collections[array_key_last($collections)];
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $b = $network->server('b');
            $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce($collections, $collections, null);
            $network->within('b', static fn () => PeerSourceInterestFrames::publish($b, $collections, []));
            $pipe = $network->link('a', 'b');
            $network->run();
            $incomplete = new ReflectionProperty($confirmation, 'incomplete');
            self::assertSame([], $incomplete->getValue($confirmation), 'Activation only admits the subscription');
            self::assertFalse($confirmation->admits($last, 3, 1), 'Unaddressed collections still hold their first snapshot');
            $network->within('b', fn () => $this->phase($reader, 'dispatchSignals'));
            self::assertLessThan(count($collections), count($incomplete->getValue($confirmation)));
            $network->within('b', fn () => $this->drainManager($reader));
            $network->run();

            $pictures = array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::SourceInterest);
            self::assertCount(1, $pictures);
            $picture = reset($pictures);
            self::assertSame($collections, $picture->picture->rtCollections);
            self::assertCount(count($collections), $incomplete->getValue($confirmation));

            $a = $network->server('a');
            $network->within('a', static function () use ($a, $picture): void {
                [$session] = $a->rtSnapshotSessions();
                $a->sendSourceInterestAnswered($session, $picture->version, []);
            });
            $network->run();
            self::assertCount(count($collections), $incomplete->getValue($confirmation), 'The socket only admits the answer');
            $network->within('b', fn () => $this->phase($reader, 'dispatchSignals'));
            self::assertTrue($confirmation->isAwaited($last));
            $network->within('b', fn () => $this->drainManager($reader));
            self::assertFalse($confirmation->isAwaited($last));
            self::assertSame([], $incomplete->getValue($confirmation));
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testABroadcastQueryRechecksEachCollectionAtThePeersTurn(): void
    {
        $rows = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $other = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $link = $network->link('a', 'b');
            $network->run();
            $b = $network->server('b');
            [$session] = $b->rtSnapshotSessions();
            $network->within('b', static function () use ($b, $reader, $session, $rows, $other): void {
                $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
                $confirmation->awaitPeers(true);
                $confirmation->announce([$rows, $other], [], null);
                $walk = $b->captureBroadcastDelivery(static fn () => $b->broadcastRtSnapshotQuery([$rows, $other]));
                $session->requestRtSnapshot($rows);
                foreach ($walk as $_) {
                }
            });
            $network->run();
            $queries = array_values(array_filter(
                array_map(PeerDTO::fromWire(...), $link->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotQueryDTO,
            ));
            self::assertEquals([new PeerRtSnapshotQueryDTO('b', [$other])], $queries);
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnInitialAndFirstConfirmationQueryTogetherAskEachHolderOnce(bool $broadFirst): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce([$collection], [$collection], null);
            $network->addNode('c');
            $a = $network->link('a', 'b');
            $c = $network->link('c', 'b');
            $network->run();
            $b = $network->server('b');
            $sessions = [];
            foreach ($b->rtSnapshotSessions() as $session) {
                $sessions[$session->nodeId] = $session;
            }

            $network->within('b', function () use ($b, $sessions, $reader, $confirmation, $collection, $broadFirst): void {
                $this->drainManager($reader);
                $confirmation->noteAnswered($sessions['a'], 2, []);
                $confirmation->noteAnswered($sessions['c'], 2, []);
                self::assertFalse($confirmation->isAwaited($collection));
                $read = $confirmation->readInterest($collection);
                $broad = static function () use ($b, $collection, $read): void {
                    foreach ($b->rtHolderQueryDelivery($b->rtHolderQuerySlots(), [new RtHolderQuery($collection, $read, true, true)]) as $_) {
                    }
                };
                if ($broadFirst) {
                    $broad();
                }
                $b->sendRtSnapshotQueryToNode($sessions['a'], [], queries: [new RtHolderQuery($collection, $read, true, false)]);
                if (!$broadFirst) {
                    $broad();
                }
            });
            $network->run();
            foreach ([$a, $c] as $pipe) {
                $queries = array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b')),
                    static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotQueryDTO);
                self::assertEquals([new PeerRtSnapshotQueryDTO('b', [$collection])], array_values($queries));
            }
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOverlappingReadyPassesSendTheSameOrdinaryCueOnlyOnce(bool $reblockAtPack): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $gate = $reader->rtCopyConfirmation();
            $gate->awaitPeers(true);
            $gate->announce([$collection], [$collection], null);
            $pipe = $network->link('a', 'b');
            $network->run();
            $server = $network->server('b');
            [$session] = $server->rtSnapshotSessions();
            $network->within('b', function () use ($reader, $gate, $server, $session, $collection, $reblockAtPack): void {
                $gate->noteFirstHolderQuery($session, [$collection]);
                $this->drainManager($reader);
                $cue = new RtHolderQuery($collection, $gate->readInterest($collection), false, false);
                $server->sendRtSnapshotQueryToNode($session, [], queries: [$cue]);
                self::assertTrue($gate->hasDeferredHolderQueries($session, $collection));
                $gate->noteAnswered($session, 2, []);
                if ($reblockAtPack) {
                    $server->setPeerRefusalFactory(static function (PeerDTO $frame) use ($gate, $session): null {
                        if ($frame instanceof PeerRtSnapshotQueryDTO) {
                            $gate->beginInitialAddress($session);
                        }
                        return null;
                    });
                }

                $first = $gate->queueDeferredHolderQueriesDelivery([$collection]);
                $first->current();
                $first->next();
                $second = $gate->queueDeferredHolderQueriesDelivery([$collection]);
                foreach ([$second, $first] as $pass) {
                    while ($pass->valid()) {
                        $pass->next();
                    }
                    foreach ($pass->getReturn() as $holder => $queries) {
                        $server->sendRtSnapshotQueryToNode($holder, [], queries: $queries);
                    }
                }
                if ($reblockAtPack) {
                    self::assertTrue($gate->hasDeferredHolderQueries($session, $collection));
                    $server->setPeerRefusalFactory(static fn (): null => null);
                    SignalDispatcherFixture::queue(
                        $reader, static fn (SignalDispatch $dispatch): Generator => $reader->finishSourceInterestSubscription($session, $dispatch),
                    );
                    $this->drainManager($reader);
                }
            });
            $network->run();
            $queries = array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotQueryDTO);
            self::assertEquals([new PeerRtSnapshotQueryDTO('b', [$collection])], array_values($queries));
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testFullLocalOwnershipKeepsReadersReadyWhileThePeerHasOlderInterest(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::SET_ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $agents = $reader->getAgentManagerDaemon();
            $gate = $reader->rtCopyConfirmation();
            $gate->awaitPeers(true);
            $network->link('a', 'b');
            $network->run();
            [$session] = $network->server('b')->rtSnapshotSessions();
            $network->within('b', function () use ($reader, $agents, $gate, $session, $collection): void {
                $this->drainManager($reader);
                $this->phase($reader, 'attachRtOwnershipEventLoop');
                $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('local-owner', [$collection]));
                $this->phase($reader, 'dispatchRtOwnership');
                $gate->announce([$collection], [], null);
                $session->requestRtSnapshot($collection);
                $session->requestRtSnapshotAgain($collection, byLiveChange: true);
                self::assertTrue($gate->admits($collection, 9, 1));
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testInterestAdmissionLeavesTheReadyWalkToTheDispatchPortions(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $gate = $reader->rtCopyConfirmation();
            $gate->awaitPeers(true);
            $network->link('a', 'b');
            $network->run();
            $server = $network->server('b');
            [$session] = $server->rtSnapshotSessions();
            $cueCount = 128;
            $packed = 0;
            $server->setPeerRefusalFactory(static function (PeerDTO $frame) use (&$packed): null {
                if ($frame instanceof PeerRtSnapshotQueryDTO) {
                    ++$packed;
                }
                return null;
            });
            $network->within('b', function () use ($reader, $gate, $server, $session, $collection, $loop, $cueCount, &$packed): void {
                $gate->noteFirstHolderQuery($session, [$collection]);
                $this->drainManager($reader);
                $gate->requireRemoteCopies([$collection]);
                $gate->noteAnswered($session, 2, []);
                $gate->beginInitialAddress($session);
                $read = $gate->readInterest($collection);
                for ($i = 0; $i < $cueCount; ++$i) {
                    $server->sendRtSnapshotQueryToNode($session, [], queries: [new RtHolderQuery($collection, $read, false, false)]);
                }
                foreach ($gate->finishInitialAddress($session) as $_) {
                }
                $reader->noteRtInterestAdmissionProgress($session, $collection);
                self::assertTrue($gate->hasDeferredHolderQueries($session, $collection));
                self::assertSame(0, $packed);
                $this->phase($reader, 'dispatchSignals');
                self::assertTrue($this->phase($reader, 'hasRunnableSignalDispatch'));

                $independent = false;
                $work = $loop->createReadyWork(static function () use (&$independent): void {
                    $independent = true;
                });
                $work->markReady();
                $loop->tick();
                self::assertTrue($independent);
                self::assertLessThan($cueCount, $packed);
                $work->close();

                $gate->beginInitialAddress($session);
                $this->drainManager($reader);
                self::assertTrue($gate->hasDeferredHolderQueries($session, $collection));
                self::assertSame(0, $packed);
                foreach ($gate->finishInitialAddress($session) as $_) {
                }
                $reader->noteRtInterestAdmissionProgress($session, $collection);
                $this->drainManager($reader);
                self::assertSame($cueCount, $packed);
                self::assertFalse($gate->hasDeferredHolderQueries($session, $collection));
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testClaimReleaseRegistersTheSelectedRepairsAndRechecksOnlyPostponedClaims(bool $postponed): void
    {
        $collections = array_map(static fn (int $number): string => 'release-' . $number, range(1, 96));
        $selected = $collections[0];
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $agents = $reader->getAgentManagerDaemon();
            $gate = $reader->rtCopyConfirmation();
            $gate->awaitPeers(true);
            $server = $network->server('b');
            $network->addNode('c');
            foreach (['a', 'c'] as $holder) {
                $network->link($holder, 'b');
            }
            $network->run();
            $sessions = $server->rtSnapshotSessions();
            $network->within('b', function () use ($reader, $agents, $gate, $server, $collections, $postponed): void {
                $this->drainManager($reader);
                if (!$postponed) {
                    PeerSourceInterestFrames::publish($server, $collections, []);
                }
                $this->phase($reader, 'attachRtOwnershipEventLoop');
                $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('local-owner', $collections));
                $this->phase($reader, 'dispatchRtOwnership');
                $gate->announce($collections, [], null);
            });
            foreach (['a', 'c'] as $holder) {
                $network->within($holder, static fn () => $network->server($holder)->announceRtClaims([
                    new PeerRtClaimEntry('owner', 'owner', null, $collections),
                ]));
            }
            $network->run();
            $packed = [];
            $server->setPeerRefusalFactory(static function (PeerDTO $frame) use ($sessions, $collections, $postponed, &$packed): null {
                if (!$frame instanceof PeerRtSnapshotRequestDTO) {
                    return null;
                }
                if (!$postponed && $packed === []) {
                    foreach ($sessions as $session) {
                        $last = PeerRtSnapshotRequestDTO::FIRST_REPAIR_ID + count($collections) - 1;
                        self::assertNotNull($session->rtSnapshotRepair($last), 'Every selected repair is registered before the first send');
                    }
                }
                $packed[] = $frame->collectionKey;
                return null;
            });
            $network->within('b', function () use ($reader, $agents, $gate, $collections, $postponed, &$packed): void {
                $this->drainManager($reader);
                $agents->handleRtSourceReleased(new WorkerRtSourceReleasedDTO('local-owner'));
                $this->phase($reader, 'dispatchRtOwnership');
                foreach ($collections as $collection) {
                    self::assertTrue($gate->isAwaited($collection));
                }
                self::assertSame([], $packed);
                $this->phase($reader, 'dispatchSignals');
                self::assertSame([], $packed, 'The first ownership portion is still preparing the cohort');
                if (!$postponed) {
                    for ($portion = 0; $portion < 64 && $packed === []; ++$portion) {
                        $this->phase($reader, 'dispatchSignals');
                    }
                    self::assertNotEmpty($packed);
                    self::assertLessThan(count($collections) * 2, count($packed));
                }
                $this->drainManager($reader);
            });
            if ($postponed) {
                $network->within('a', static fn () => $network->server('a')->announceRtClaims([
                    new PeerRtClaimEntry('owner', 'owner', null, [$selected]),
                ]));
                $network->within('c', static fn () => $network->server('c')->announceRtClaims([]));
                $network->run();
                $network->within('b', function () use ($reader, $gate, $server, $collections, $selected): void {
                    $this->drainManager($reader);
                    PeerSourceInterestFrames::publish($server, $collections, []);
                    self::assertTrue($gate->isAwaited($selected));
                    self::assertFalse($gate->isAwaited($collections[1]));
                });
                self::assertSame([$selected], $packed);
            } else {
                self::assertSame([...$collections, ...$collections], $packed);
            }
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testInterruptedReleaseLeavesTheNextReleaseBehindItsOwnBarrier(bool $afterBarrierCommit): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $agents = $reader->getAgentManagerDaemon();
            $confirmation = $reader->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $server = $network->server('b');
            $network->link('a', 'b');
            $network->run();
            [$session] = $server->rtSnapshotSessions();
            $localClaim = new WorkerRtSourceRegisteredDTO('local-owner', [$collection]);
            $release = new WorkerRtSourceReleasedDTO('local-owner');
            $network->within('b', function () use ($reader, $agents, $session, $localClaim): void {
                $this->drainManager($reader);
                $reader->noteSourceInterestAnswered($session, PeerSourceInterestAnsweredDTO::forVersion('a', 2, []));
                $this->drainManager($reader);
                $this->phase($reader, 'attachRtOwnershipEventLoop');
                $agents->handleRtSourceRegistered($localClaim);
                $this->phase($reader, 'dispatchRtOwnership');
                $this->drainManager($reader);
            });
            $network->within('a', static fn () => $network->server('a')->announceRtClaims([
                new PeerRtClaimEntry('owner', 'owner', null, [$collection]),
            ]));
            $network->run();

            $attempts = [];
            if ($afterBarrierCommit) {
                $reader->offering = static fn () => $agents->handleRtSourceRegistered($localClaim);
            }
            $server->setPeerRefusalFactory(static function (PeerDTO $frame) use (
                $session, $agents, $localClaim, &$attempts, $afterBarrierCommit,
            ): null {
                if ($frame instanceof PeerRtSnapshotRequestDTO) {
                    $attempts[] = $session->rtSnapshotRepair($frame->repairId);
                    if (!$afterBarrierCommit && count($attempts) === 1) {
                        $agents->handleRtSourceRegistered($localClaim);
                    }
                }
                return null;
            });
            $network->within('b', function () use ($reader, $agents, $confirmation, $session, $collection, $release, &$attempts): void {
                $this->drainManager($reader);
                $agents->handleRtSourceReleased($release);
                $this->phase($reader, 'dispatchRtOwnership');
                $this->drainManager($reader);
                self::assertCount(1, $attempts);
                self::assertTrue($confirmation->admits($collection, 1, 1));

                $this->phase($reader, 'dispatchRtOwnership');
                $this->drainManager($reader);
                $agents->handleRtSourceReleased($release);
                self::assertFalse($confirmation->admits($collection, 2, 1));
                self::assertNotNull($attempts[0]);
                self::assertSame(PeerRtSnapshotOutcome::Superseded, $attempts[0]->outcome);
                self::assertNull($session->rtSnapshotRepair($attempts[0]->repairId));

                $this->phase($reader, 'dispatchRtOwnership');
                $this->drainManager($reader);
                self::assertCount(2, $attempts);
                self::assertNotNull($attempts[1]);
                self::assertTrue($confirmation->isAwaited($collection));
                $reader->noteSourceInterestAnswered($session, PeerSourceInterestAnsweredDTO::forRepair('a', $attempts[1]->repairId, false));
                $this->drainManager($reader);
                self::assertTrue($confirmation->admits($collection, 2, 1));
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    public function testAGapFinishesDeferredQueriesAndRepairsForTheOldSession(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $gate = $reader->rtCopyConfirmation();
            $gate->awaitPeers(true);
            $server = $network->server('b');
            $network->link('a', 'b');
            $network->run();
            [$session] = $server->rtSnapshotSessions();
            $network->within('b', function () use ($reader, $gate, $server, $session, $collection): void {
                $this->drainManager($reader);
                PeerSourceInterestFrames::publish($server, [], []);
                $gate->announce([$collection], [], null);
                $position = $session->session->nextPosition();
                // The local packer refuses a report it cannot encode, leaving the subscriber in place.
                PeerSourceInterestFrames::publish($server, [$collection], [NAN]);
                self::assertSame($position, $session->session->nextPosition());
                $read = $gate->readInterest($collection);
                $server->sendRtSnapshotQueryToNode($session, [], queries: [new RtHolderQuery($collection, $read, false, false)]);
                $session->requestRtSnapshot($collection);
                self::assertTrue($gate->hasDeferredHolderQueries($session, $collection));
                self::assertTrue($gate->isAwaited($collection));

                foreach (['records', 'settings', 'users'] as $dbCollection) {
                    PeerSourceInterestFrames::publish($server, [$collection], [$dbCollection]);
                    $server->sendRtSnapshotQueryToNode($session, [], queries: [new RtHolderQuery($collection, $read, false, false)]);
                    self::assertFalse($gate->hasDeferredHolderQueries($session, $collection));
                    self::assertTrue($gate->isAwaited($collection));
                }
                self::assertNull($session->session->endReason());
                self::assertNull($session->rtSnapshotRepair(PeerRtSnapshotRequestDTO::FIRST_REPAIR_ID));
            });
            $network->restart('a');
            $pipe = $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($reader));
            $network->run();
            [$replacement] = $server->rtSnapshotSessions();
            self::assertNotSame($session, $replacement);
            $network->within('b', function () use ($reader, $replacement, $gate): void {
                $reader->noteSourceInterestAnswered($replacement, PeerSourceInterestAnsweredDTO::forVersion(
                    'a', $replacement->sourceInterestAttempt()->version, [],
                ));
                $this->drainManager($reader);
            });
            $network->run();
            self::assertTrue($gate->admits($collection, 9, 1));
            $queries = array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotQueryDTO);
            self::assertEquals([new PeerRtSnapshotQueryDTO('b', [$collection])], array_values($queries));
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false, false, 'keep'])]
    #[TestWith([false, true, 'keep'])]
    #[TestWith([true, false, 'keep'])]
    #[TestWith([true, true, 'keep'])]
    #[TestWith([false, false, 'filled'])]
    #[TestWith([true, false, 'unread'])]
    #[TestWith([false, false, 'ended'])]
    public function testBroadHolderQueryKeepsItsCuePastAnotherSessionsBarrier(bool $first, bool $between, string $next): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $gate = $reader->rtCopyConfirmation();
            $gate->awaitPeers(true);
            $gate->announce([$collection], [$collection], null);
            $network->within('b', static fn () => RtSnapshot::replace(
                $collection, ['own' => ['id' => 'own', 'name' => 'Other origin']],
            ));
            $network->addNode('c');
            $network->link('a', 'b');
            $holder = $network->link('c', 'b');
            $network->run();
            $server = $network->server('b');
            [$firstSlot, $secondSlot] = $server->rtSnapshotSessions();
            $queries = static fn (): array => array_values(array_filter(
                array_map(PeerDTO::fromWire(...), $holder->deliveredFrames('b')),
                static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotQueryDTO,
            ));
            $network->within('b', function () use ($reader, $server, $gate, $collection, $first, $between, $firstSlot, $secondSlot): void {
                $this->drainManager($reader);
                $gate->noteAnswered($firstSlot, 2, []);
                $gate->noteAnswered($secondSlot, 2, []);
                if (!$first) {
                    RtSnapshot::replace($collection, []);
                }
                if ($between) {
                    $opened = false;
                    $server->setPeerRefusalFactory(static function (PeerDTO $frame) use ($gate, $firstSlot, &$opened): null {
                        if (!$opened && $frame instanceof PeerRtSnapshotQueryDTO) {
                            $opened = true;
                            $gate->beginInitialAddress($firstSlot);
                        }

                        return null;
                    });
                } else {
                    $gate->beginInitialAddress($firstSlot);
                }
                new ReflectionMethod(DaemonManager::class, 'queueBroadRtHolderQuery')->invoke($reader, $server, [$collection], null, $first);
                $this->drainManager($reader);
            });
            $network->run();
            self::assertSame([], $queries());

            $network->within('b', function () use ($gate, $reader, $firstSlot, $secondSlot, $collection, $next): void {
                if ($next === 'filled') {
                    RtSnapshot::replace($collection, ['new' => ['id' => 'new', 'name' => 'New local row']]);
                } elseif ($next === 'unread') {
                    $gate->announce([], [], null);
                } elseif ($next === 'ended') {
                    $secondSlot->session->end(PeerSessionEndReason::PeerEnded);
                }
                SignalDispatcherFixture::queue(
                    $reader, static fn (SignalDispatch $dispatch): Generator => $reader->finishSourceInterestSubscription($firstSlot, $dispatch),
                );
                $this->drainManager($reader);
            });
            $network->run();
            self::assertEquals($next === 'keep' ? [new PeerRtSnapshotQueryDTO('b', [$collection])] : [], $queries());
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith(['answer'])]
    #[TestWith(['end'])]
    #[TestWith(['refusal'])]
    public function testSourceInterestRegistersBeforeCountingTheRecipientAsAddressed(string $event): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $b = $network->server('b');
            $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
            $confirmation->awaitPeers(true);
            $confirmation->announce([], [], null);
            $network->within('b', static fn () => PeerSourceInterestFrames::publish($b, [], []));
            $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($reader));
            $network->run();
            [$session] = $b->rtSnapshotSessions();
            $failure = new RuntimeException('The local packer could not prepare the frame');
            $beforeAddressed = null;
            $confirmed = null;
            $b->setPeerRefusalFactory(static function (PeerDTO $frame) use ($confirmation, $session, $collection, $event, $failure): null {
                if (!$frame instanceof PeerTopicChangeDTO || $frame->topic !== PeerTopicName::SourceInterest) {
                    return null;
                }
                if ($event === 'answer') {
                    self::assertSame([], $confirmation->noteAnswered($session, $frame->version, []));
                } elseif ($event === 'end') {
                    $session->session->end(PeerSessionEndReason::PeerEnded);
                } else {
                    throw $failure;
                }
                self::assertFalse($confirmation->admits($collection, 9, 1));

                return null;
            });
            try {
                $network->within('b', static function () use ($b, $confirmation, $collection, &$beforeAddressed, &$confirmed): void {
                    $b->announceSourceInterest(
                        new SourceInterestPicture([$collection], []),
                        static fn (?int $version) => $confirmation->announce([$collection], [$collection], $version),
                        static function (int $version) use ($confirmation, $collection, &$beforeAddressed, &$confirmed): void {
                            $beforeAddressed = $confirmation->admits($collection, 9, 1);
                            $confirmed = $confirmation->addressed($version);
                        },
                    );
                });
                self::assertNotSame('refusal', $event);
            } catch (ClusterException $raised) {
                self::assertSame('refusal', $event);
                self::assertSame($failure, $raised->getPrevious());
            }
            self::assertFalse($beforeAddressed);
            self::assertSame($event === 'answer' ? [$collection] : [], $confirmed);
            if ($event === 'end') {
                self::assertFalse($confirmation->admits($collection, 10, 1));
                $network->within('b', fn () => $this->drainManager($reader));
            }
            self::assertSame($event !== 'refusal', $confirmation->admits($collection, 10, 1));
            self::assertSame($event === 'end' ? [] : [$session], $b->rtSnapshotSessions());
        } finally {
            $network->close();
            $loop->close();
        }
    }

    /**
     * The reader's staging of a snapshot that came on the old link is canceled by a write of its area
     * here once the link was replaced: the snapshot is refused and asked for again on the new link -
     * the same session carries the addressed repair, including while it waits for a new writer.
     */
    #[TestWith(['keep'])]
    #[TestWith(['remove'])]
    #[TestWith(['add-again'])]
    public function testASnapshotCanceledOnceItsLinkWasReplacedChecksTheOriginalReading(string $interest): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        $woken = [];
        $b->setRtSyncStreamWake(static function (RtSyncStreamChannel $channel) use (&$woken): void {
            // The reader's pass comes once the link is replaced.
            $woken[] = $channel;
        });
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $this->acknowledgeBootstrap($oldA, $oldB);
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'Ada'], 's1' => ['id' => 's1', 'name' => 'Grace']]);
        $reader = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($reader, [$b]);
        $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
        $confirmation->awaitPeers(true);
        $confirmation->announce([$collection], [$collection], 2);
        $confirmation->address($oldB[0]->nodeSession(), 2, [$collection], false);
        $confirmation->addressed(2);
        PeerSourceInterestFrames::publish($a, [$collection], []);
        PeerSourceInterestFrames::publish($b, [$collection], []);
        $change = PeerSourceInterestFrames::change([$collection], [], 2);
        self::assertEquals([$change], $this->take($oldA));
        self::assertEquals([$change], $this->take($oldB));
        $this->assertControlPositions($oldA[0], 4, 5, 4);
        $this->assertControlPositions($oldB[0], 4, 5, 4);
        $oldA[0]->rtSyncStream()->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-a');
        $snapshot = $this->relay($oldA, $oldB);
        self::assertCount(1, $snapshot);
        // The reader took the snapshot and has not applied it: its part is written again, and read in silence.
        $new = $this->connect($a, $b, true,
            [$change, $snapshot[0]],
            [$change],
        );
        Hilos::$cluster->registerRtSyncSink($reader);
        $session = $new[1][0]->nodeSession();
        $previous = new ReflectionProperty($confirmation, 'incomplete')->getValue($confirmation)[$collection][$session];
        $reader->staging = static function () use ($runtime, $confirmation, $collection, $interest): void {
            if ($interest !== 'keep') {
                $confirmation->announce([], [], null);
                if ($interest === 'add-again') {
                    $confirmation->announce([$collection], [], null);
                }
            }
            $runtime->rows->remove('s1');
        };

        $stream = $new[1][0]->rtSyncStream();
        self::assertSame([$stream, $stream], $woken, 'The session\'s one stream is woken by the snapshot, then by its new writer');
        $reader->wakeRtSyncStream($stream);

        $expected = [new PeerSessionAckDTO(5)];
        if ($interest === 'keep') {
            $expected[] = new PeerRtSnapshotRequestDTO('node-b', $collection, 1);
        }
        self::assertEquals($expected, $this->take($new[1]));
        self::assertSame($stream, end($woken), 'Draining control wakes the same session for its RT answer');
        $reader->wakeRtSyncStream($stream);
        $part = $snapshot[0]->frame;
        self::assertEquals([
            new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Refused)),
        ], $this->take($new[1]));
        if ($interest !== 'keep') {
            self::assertSame(PeerRtSnapshotOutcome::InterestRemoved, $previous->outcome);
            self::assertNull($session->rtSnapshotRepair(1));
            if ($interest === 'remove') {
                $confirmation->announce([$collection], [], null);
            }
            self::assertTrue($session->requestRtSnapshotAgain($collection, true));
            self::assertEquals([new PeerRtSnapshotRequestDTO('node-b', $collection, 1)], $this->take($new[1]));
        }
        self::assertSame([], array_filter($this->take($oldB), static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotRequestDTO),
            'The old link asks nothing');
        self::assertTrue($confirmation->isAwaited($collection), 'The copy awaits the owner once more');
        // The new link goes too; its socket is left to the tear-down.
        new ReflectionMethod(PeerLink::class, 'onClose')->invoke($new[1][0]);
        self::assertTrue($b->requestRtSnapshotAgain('node-a', $collection, false), 'The exact session takes a repair even without its writer');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSameOriginOfferFollowsMultipartSnapshotDispositionAcrossACut(bool $refused): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $first = $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($reader));
            $network->run();
            $first->hold('b');

            $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
            $atOffer = [];
            $reader->receivingOffer = static function (PeerNodeSession $session) use (&$atOffer, $confirmation, $collection): void {
                $atOffer[] = [
                    $session,
                    $session->rtSyncStream()->incomingCompletedThrough(),
                    $confirmation->wasHandedOver($collection, $session->nodeId),
                    RtSnapshot::row($collection, 'first'),
                ];
            };
            $held = $network->server('b')->rtSnapshotSessions()[0];
            $opened = false;
            $reader->staging = static function () use (&$opened, $reader, $refused, $collection): void {
                $opened = true;
                if ($refused) {
                    // This row changes owners before its part of the snapshot arrives.
                    $reader->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(
                        'new-owner', [$collection], keysByCollection: [$collection => ['last']],
                    ));
                }
            };
            $patch = ['top-up' => ['id' => 'top-up', 'name' => 'from the holder']];
            $network->within('a', static function () use ($network, $collection, $patch): void {
                $server = $network->server('a');
                $rows = ['first' => ['id' => 'first', 'name' => 'snapshot']];
                for ($row = 0; $row < 16; ++$row) {
                    $rows['row-' . $row] = ['id' => 'row-' . $row, 'name' => str_repeat('x', 2048)];
                }
                $rows['last'] = ['id' => 'last', 'name' => 'previous owner'];
                RtSnapshot::replace($collection, $rows);
                [$session] = $server->rtSnapshotSessions();
                $server->streamRtSnapshotToSession($session, $collection, RtSnapshotScope::whole(), false);
                $server->sendRtReplicaOfferToNode($session, null, $collection, $patch);
            });
            for ($round = 0; $round < 16 && !$opened; ++$round) {
                $network->run();
                $network->within('b', fn () => $this->phase($reader, 'dispatchSignalsWithinBudget'));
            }
            self::assertTrue($opened, 'The opening part reached staging before the cut');
            $lines = $first->deliveredFrames('a');
            $firstPart = array_find(array_map(PeerDTO::fromWire(...), $lines), static fn (PeerDTO $frame): bool =>
                $frame instanceof PeerRtSyncStreamDTO && $frame->frame->isPart());
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $firstPart);
            self::assertFalse($firstPart->frame->final);
            $sequence = $firstPart->frame->sequence;
            $offerLine = array_find($lines, static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerRtReplicaOfferDTO);
            self::assertNotNull($offerLine, 'The control offer has already crossed to the reader');
            $wire = json_decode($offerLine, true, flags: JSON_THROW_ON_ERROR);
            self::assertNotNull(PeerSessionWire::envelopeOf($wire, $offerLine));
            self::assertSame($sequence, PeerSessionWire::afterOf(PeerDTO::fromWire($offerLine), $wire));
            self::assertSame([], $atOffer, 'The reader has not evaluated the offer while the snapshot is open');
            $network->within('b', static fn () => self::assertSame([], RtSnapshot::rows($collection)));
            $first->cut();
            $network->run();
            $second = $network->link('a', 'b');
            $stream = $held->rtSyncStream();
            // The peer needs another turn for each credit granted by the reader's FIFO.
            for ($round = 0; $round < ScriptedPeerNetwork::MAX_ROUNDS; ++$round) {
                $network->run();
                if (!$network->within('b', fn () => $this->phase($reader, 'hasRunnableSignalDispatch'))) {
                    break;
                }
                $network->within('b', fn () => $this->drainManager($reader, refreshRtShare: true));
            }
            self::assertLessThan(ScriptedPeerNetwork::MAX_ROUNDS, $round, 'The resumed network and reader settled');
            self::assertSame($sequence, $stream->incomingCompletedThrough(), 'The resumed snapshot reached a closing disposition');
            self::assertFalse($stream->isReading(), 'The reader finished staging the resumed snapshot');
            $answers = [];
            foreach ($second->deliveredFrames('b') as $wire) {
                $frame = PeerDTO::fromWire($wire);
                if ($frame instanceof PeerRtSyncStreamDTO && $frame->frame->isAnswer()
                    && $frame->frame->streamId === $firstPart->frame->streamId && $frame->frame->sequence === $sequence) {
                    $answers[] = $frame->frame->status;
                }
            }
            self::assertContains($refused ? RtSyncStreamStatus::Refused : RtSyncStreamStatus::Applied, $answers);
            self::assertSame([[$held, $sequence, !$refused, $refused ? null : ['id' => 'first', 'name' => 'snapshot']]], $atOffer,
                'Exactly one offer enters the master, through the same holder session after the snapshot disposition');
            $network->within('b', static function () use ($collection, $patch, $refused): void {
                if ($refused) {
                    self::assertSame($patch, RtSnapshot::rows($collection), 'The offer runs after refused staging has closed');
                } else {
                    self::assertSame('snapshot', RtSnapshot::row($collection, 'first')['name']);
                    self::assertNull(RtSnapshot::row($collection, 'top-up'), 'The completed snapshot speaks for its origin');
                }
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testQueuedOfferUsesItsHolderSessionAcrossAChangeOfWriter(bool $restart): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $network = new ScriptedPeerNetwork();
        $loop = new EventLoop();
        try {
            $reader = $this->scriptedReader($network, $loop);
            $first = $network->link('a', 'b');
            $network->run();
            $network->within('b', fn () => $this->drainManager($reader));
            $network->run();
            $held = $network->server('b')->rtSnapshotSessions()[0];
            $receivedBy = [];
            $reader->receivingOffer = static function (PeerNodeSession $session) use (&$receivedBy): void {
                $receivedBy[] = $session;
            };
            $network->within('b', static function () use ($reader): void {
                SignalDispatcherFixture::queue($reader, static function (): Generator {
                    yield;
                    for ($step = 0; $step < 256; ++$step) {
                        yield;
                    }
                });
            });
            $patch = ['top-up' => ['id' => 'top-up', 'name' => 'from another origin']];
            $network->within('a', static function () use ($network, $collection, $patch): void {
                $server = $network->server('a');
                [$session] = $server->rtSnapshotSessions();
                $server->sendRtReplicaOfferToNode($session, 'node-c', $collection, $patch);
            });
            $network->run();
            self::assertContainsEquals(
                new PeerRtReplicaOfferDTO('node-c', $collection, $patch),
                array_map(PeerDTO::fromWire(...), $first->deliveredFrames('a')),
            );
            self::assertSame([$held], $receivedBy, 'The master has taken the offer from the original holder');
            $network->within('b', static fn () => self::assertSame([], RtSnapshot::rows($collection)));
            $first->cut();
            $network->run();
            if ($restart) {
                $network->restart('a');
            }
            $network->link('a', 'b');
            $network->run();
            $current = $network->server('b')->rtSnapshotSessions()[0];
            self::assertSame(!$restart, $held === $current);
            self::assertSame($restart ? PeerSessionEndReason::NewStart : null, $held->session->endReason());
            $network->within('b', function () use ($reader, $collection, $patch, $restart): void {
                self::assertSame([], RtSnapshot::rows($collection), 'The queued offer still waits for the master FIFO');
                $this->drainManager($reader);
                self::assertSame($restart ? [] : $patch, RtSnapshot::rows($collection), 'Only a live holder session contributes the row');
            });
        } finally {
            $network->close();
            $loop->close();
        }
    }

    /** Native completion and real peer filters reproduce the partial operation owner's lost-delta window. */
    public function testMissingQueryWaitsForItsOwnInterestBeforeAFullReplicaFromAPartialOwner(): void
    {
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$routeA, $routeB] = $this->connect($a, $b, false);
        $reader = new ReaderRepairManager();
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($reader, [$a]);
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$b]);
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        $remoteRuntime = new DaemonManagerRtSyncPeerTestRtContext();
        $remoteRuntime->configure();
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO(
            'update-owner', [$collection], [$collection],
        ));
        self::assertTrue($owner->getAgentManagerDaemon()->rtNodeSourceMap()->owns($collection));
        self::assertFalse($owner->getAgentManagerDaemon()->rtNodeSourceMap()->ownsFully($collection));
        Hilos::$rt = $remoteRuntime;
        RtSnapshot::replace($collection, ['x' => ['id' => 'x', 'name' => 'v0']]);
        Hilos::$rt = $runtime;
        $loop = new EventLoop();
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($reader, $loop);
        $this->phase($reader, 'attachSignalDispatchEventLoop');
        Hilos::$cluster->registerRtSyncSink($reader);
        $this->phase($reader, 'attachReaderInterestEventLoop');
        try {
            $this->nativeReport($loop, $reader, new WorkerSourceInterestDTO(array_fill(0, 2048, 'old'), ['old-db'], 1));
            $this->phase($reader, 'dispatchSignals');
            $this->nativeReport($loop, $reader, new WorkerSourceInterestDTO(array_fill(0, 2048, $collection), ['future-db'], 1));
            for ($portion = 0; $portion < 4096 && !$reader->getAgentManagerDaemon()->hasChangedReaderInterest(); ++$portion) {
                $this->phase($reader, 'dispatchSignals');
            }
            self::assertTrue($reader->getAgentManagerDaemon()->hasChangedReaderInterest());
            $this->phase($reader, 'dispatchReaderInterest');
            $this->phase($reader, 'dispatchMissingRtCollections');
            $this->drainManager($reader);
            Hilos::$rt = $remoteRuntime;
            Hilos::$cluster->registerRtSyncSink($owner);
            $first = $this->relay($routeA, $routeB);
            self::assertEquals([new PeerSessionAckDTO(4), PeerSourceInterestFrames::change(['old'], ['old-db'], 2)], $first,
                'A collection whose copy waits for the answer is not asked about on the move');
            $this->assertControlPositions($routeB[0], 5, 5, 4);
            Hilos::$rt = $runtime;
            Hilos::$cluster->registerRtSyncSink($reader);
            $earlyOffers = $this->relay($routeB, $routeA);
            self::assertEquals([PeerSourceInterestAnsweredDTO::forVersion('node-b', 2, [])], $earlyOffers,
                'The partial owner answers without a future-scope row');
            $this->assertControlPositions($routeA[0], 5, 5, 5);
            $this->drainManager($reader);
            // Between the two completed announcements, a lawful update owner changes its row.
            Hilos::$rt = $remoteRuntime;
            RtSnapshot::replace($collection, ['x' => ['id' => 'x', 'name' => 'v1']]);
            $b->broadcastRtSync(SignalTypeConstants::RT_SYNC_UPDATED, new SignalDTO(
                new SignalSource(SignalSource::RT), new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                new SignalName(SignalConstants::RT_SYNC_UPDATED), new RtSyncUpdatedSignalData($collection, 'x', ['name' => 'v1']),
            ), partialOwner: true);
            Hilos::$rt = $runtime;
            self::assertSame([], $this->relay($routeB, $routeA), 'The old interest still filters the delta');
            $this->phase($reader, 'dispatchReaderInterest');
            $this->phase($reader, 'dispatchMissingRtCollections');
            $this->drainManager($reader);
            Hilos::$rt = $remoteRuntime;
            Hilos::$cluster->registerRtSyncSink($owner);
            $second = $this->relay($routeA, $routeB);
            self::assertEquals([
                new PeerSessionAckDTO(5),
                new PeerRtSnapshotQueryDTO('node-a', ['old']),
                PeerSourceInterestFrames::change([$collection], ['future-db'], 3),
            ], $second);
            $this->assertControlPositions($routeB[0], 7, 6, 5);
            Hilos::$rt = $runtime;
            Hilos::$cluster->registerRtSyncSink($reader);
            $answers = $this->relay($routeB, $routeA);
            self::assertEquals([PeerSourceInterestAnsweredDTO::forVersion('node-b', 3, [])], $answers,
                'Its automatic whole hand-over remains empty');
            $this->assertControlPositions($routeA[0], 6, 7, 7);
            $this->drainManager($reader);
            // The copy waited for the partial owner's answer, and no snapshot came with it: an owner
            // short of an operation hands nothing over, so the holders are asked once it is confirmed.
            Hilos::$rt = $remoteRuntime;
            Hilos::$cluster->registerRtSyncSink($owner);
            $query = $this->relay($routeA, $routeB);
            self::assertEquals([new PeerSessionAckDTO(6), new PeerRtSnapshotQueryDTO('node-a', [$collection])], $query,
                'The query waits for its own interest and for the answer to it');
            $this->assertControlPositions($routeB[0], 8, 7, 6);
            Hilos::$rt = $runtime;
            Hilos::$cluster->registerRtSyncSink($reader);
            $offers = $this->relay($routeB, $routeA);
            self::assertEquals([new PeerRtReplicaOfferDTO('node-b', $collection, ['x' => ['id' => 'x', 'name' => 'v1']])], $offers,
                'The partial owner answers the query');
            $this->assertControlPositions($routeA[0], 7, 8, 8);
            $this->drainManager($reader);
            self::assertSame(['x' => ['id' => 'x', 'name' => 'v1']], RtSnapshot::rows($collection),
                'The query after the fresh interest must obtain the update that the old interest filtered');
            $map = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($b);
            $this->assertReport($map, 'node-a', [$collection], ['future-db']);
            $update = new SignalDTO(
                new SignalSource(SignalSource::RT), new SignalType(SignalTypeConstants::RT_SYNC_UPDATED),
                new SignalName(SignalConstants::RT_SYNC_UPDATED), new RtSyncUpdatedSignalData($collection, 'x', ['name' => 'v2']),
            );
            $b->broadcastRtSync(SignalTypeConstants::RT_SYNC_UPDATED, $update, partialOwner: true);
            $relayed = $this->relay($routeB, $routeA);
            self::assertCount(1, $relayed);
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $relayed[0]);
            self::assertSame([1, 0, true], [$relayed[0]->frame->sequence, $relayed[0]->frame->part, $relayed[0]->frame->final]);
            $decoder = new RtSyncStreamDecoder();
            RtWorkDriver::runSynchronously($decoder->feed($relayed[0]->frame->data));
            $operation = RtWorkDriver::runSynchronously(RtSyncStreamOperation::read($decoder->finish()));
            self::assertSame(
                ['node-b', SignalTypeConstants::RT_SYNC_UPDATED, true, 'x', ['name' => 'v2'], []],
                [$operation->originNodeId, $operation->signalType, $operation->partialOwner, $operation->stateId,
                    $operation->row->toNative(), $operation->previous?->toNative()],
            );
            $this->drainManager($reader);
            self::assertSame(['x' => ['id' => 'x', 'name' => 'v2']], RtSnapshot::rows($collection));
            self::assertFalse($this->phase($reader, 'hasRunnableReaderInterest'));
        } finally {
            $this->phase($reader, 'detachReaderInterestEventLoop');
            $this->phase($reader, 'discardSignalDispatch');
            $loop->close();
        }
    }

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRuntime = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        foreach (['CLUSTER_ENABLED' => 'true', 'CLUSTER_NODE_ID' => 'local', 'CLUSTER_NODE_NAME' => 'Local',
            'CLUSTER_NODE_ROLE' => 'master', 'SOCKET_READ_BUFFER_SIZE' => '65536'] as $key => $value) {
            $this->previousValues[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        Hilos::$env = new EnvAccessor();
        Hilos::$cluster = new ClusterContext();
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$rt = $this->previousRuntime;
        Hilos::$sr = $this->previousRouter;
        foreach ($this->previousValues as $key => $value) {
            putenv($key . ($value === false ? '' : '=' . $value));
        }
        // Collect the scripted managers' cycles after the test releases its local references.
        gc_collect_cycles();
        parent::tearDown();
    }

    /**
     * @param PeerServer $server Receiver driving admitted peer work
     * @param ReaderRepairManager $reader Master receiving snapshots and source answers
     * @param string $collection Collection that master reads
     * @return Closure(Closure(): void): void A turn with the reader's own runtime and sink
     */
    private function readerTurn(PeerServer $server, ReaderRepairManager $reader, string $collection): Closure
    {
        $cluster = new ClusterContext();
        $cluster->registerRtSyncSink($reader);
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        $confirmation = $reader->rtCopyConfirmation();
        $confirmation->awaitPeers(true);
        $confirmation->announce([$collection], [], null);
        $peerWork = new ReflectionProperty(PeerServer::class, 'peerCleanup')->getValue($server);

        return static function (Closure $work) use ($cluster, $runtime, $peerWork): void {
            $producerCluster = Hilos::$cluster;
            $producerRuntime = Hilos::$rt;
            Hilos::$cluster = $cluster;
            Hilos::$rt = $runtime;
            try {
                $work();
                $peerWork->advance();
            } finally {
                Hilos::$rt = $producerRuntime;
                Hilos::$cluster = $producerCluster;
            }
        };
    }

    /**
     * @param ReaderRepairManager $reader Master that sees the answer after transport releases it
     * @param string $collection Collection whose published state the answer sees
     * @param string $stateId Snapshot row to observe
     * @return ArrayObject<int, array{int, array<string, mixed>, int, ?string}> Session identity, disposition, RT prefix and visible row
     */
    private function sourceAnswerEffects(ReaderRepairManager $reader, string $collection, string $stateId = 's0'): ArrayObject
    {
        $effects = new ArrayObject();
        $reader->receivingSourceAnswer = static function (PeerNodeSession $session, PeerSourceInterestAnsweredDTO $answer) use (
            $effects, $collection, $stateId,
        ): void {
            $effects->append([
                spl_object_id($session),
                $answer->toArray(),
                $session->rtSyncStream()->incomingCompletedThrough(),
                RtSnapshot::row($collection, $stateId)['name'] ?? null,
            ]);
        };
        return $effects;
    }

    /**
     * @param list<string> $lines Raw peer output
     * @param PeerSourceInterestAnsweredDTO $expected Exact disposition owed
     * @param int $after Last RT position the disposition must see
     * @return PeerSessionEnvelope Original numbered answer
     */
    private function assertMarkedAnswer(array $lines, PeerSourceInterestAnsweredDTO $expected, int $after): PeerSessionEnvelope
    {
        $answers = array_values(array_filter($lines,
            static fn (string $line): bool => PeerDTO::fromWire($line) instanceof PeerSourceInterestAnsweredDTO));
        self::assertCount(1, $answers);
        self::assertEquals($expected, PeerDTO::fromWire($answers[0]));
        $wire = json_decode($answers[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($after, PeerSessionWire::afterOf($expected, $wire));
        $envelope = PeerSessionWire::envelopeOf($wire, $answers[0]);
        self::assertNotNull($envelope);
        return $envelope;
    }

    /**
     * @param string $nodeId Local endpoint
     * @return PeerServer Real server with the usual marker and identity validation
     */
    private function server(string $nodeId): PeerServer
    {
        return new PeerServer('127.0.0.1', 0, NodeIdentity::of($nodeId, $nodeId, NodeRole::Master, []), [],
            PeerTestTls::unread(), PeerTestMarkers::shared(), ...PeerTestVoting::startupFor($nodeId));
    }

    /**
     * @param PeerServer $a First endpoint
     * @param PeerServer $b Second endpoint
     * @param bool $replacement Whether the preferred A-dialed duplicate replaces B's stream
     * @param list<PeerDTO> $beforeRepairA Exact replay of the dialer
     * @param list<PeerDTO> $beforeRepairB Exact replay of the acceptor
     * @param ?Closure(Closure(): void): void $readAtB Turn for B to read with its own runtime
     * @return array{array{PeerLink, Socket}, array{PeerLink, Socket}} Independent sockets, relayed byte for byte
     */
    private function connect(
        PeerServer $a,
        PeerServer $b,
        bool $replacement,
        array $beforeRepairA = [],
        array $beforeRepairB = [],
        ?Closure $readAtB = null,
    ): array {
        $first = $this->link($a, 'node-a', 'node-b', $replacement);
        $second = $this->link($b, 'node-b', 'node-a', !$replacement);
        [$dialer, $acceptor] = $replacement ? [$first, $second] : [$second, $first];
        $dialer[0]->startHandshake();
        $hello = $this->relay($dialer, $acceptor);
        self::assertCount(1, $hello);
        self::assertInstanceOf(PeerHelloDTO::class, $hello[0]);
        $welcome = $this->relay($acceptor, $dialer);
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome[0], 'No repair frame may precede the welcome');
        self::assertTrue($welcome[0]->keepNew);
        if ($replacement) {
            self::assertCount(1, $welcome);
            self::assertEquals([new PeerResumeConfirmDTO($welcome[0]->session->id)], $this->relay($dialer, $acceptor, $readAtB));
            $decision = $this->relay($acceptor, $dialer);
            self::assertEquals(new PeerResumeDecisionDTO($welcome[0]->session->id, true), $decision[0]);
            if ($acceptor[0]->candidateIdentity() !== null) {
                self::assertCount(1, $decision);
                // The relay leaves the old socket physically open. A regular post-decision frame
                // establishes the new reader before relaying either side's retained application work.
                $this->readLines($acceptor, [new PeerPongDTO()->toJson()], $readAtB);
                $replayedByAcceptor = $this->relay($acceptor, $dialer);
            } else {
                $replayedByAcceptor = array_slice($decision, 1);
            }
            $this->assertReplay($beforeRepairB, $replayedByAcceptor, $acceptor[0]->nodeSession()->session->receivedThrough());
            $replayed = $this->relay($dialer, $acceptor, $readAtB);
            $this->assertReplay($beforeRepairA, $replayed, $dialer[0]->nodeSession()->session->receivedThrough());
        } else {
            $this->assertBootstrap(array_slice($welcome, 1));
            $initial = $this->relay($dialer, $acceptor);
            self::assertEquals(new PeerSessionAckDTO(4), $initial[0]);
            $this->assertBootstrap(array_slice($initial, 1));
            // The acceptor's receipt is queued for the first relay in that direction.
            $this->assertControlPositions($acceptor[0], 4, 4, 4);
            $this->assertControlPositions($dialer[0], 4, 4, 0);
            self::assertSame($first[0], $a->activeLinkSnapshot()['node-b']);
            self::assertSame($second[0], $b->activeLinkSnapshot()['node-a']);
            self::assertNotNull($a->freezePicture($first[0]->nodeSession()));
            self::assertNotNull($b->freezePicture($second[0]->nodeSession()));
        }
        return [$first, $second];
    }

    /**
     * @param array{PeerLink, Socket} $acceptor Endpoint holding the final bootstrap receipt
     * @param array{PeerLink, Socket} $dialer Endpoint whose bootstrap is still awaiting that receipt
     */
    private function acknowledgeBootstrap(array $acceptor, array $dialer): void
    {
        self::assertEquals([new PeerSessionAckDTO(4)], $this->relay($acceptor, $dialer));
        $this->assertControlPositions($dialer[0], 4, 4, 4);
    }

    /** @param list<PeerDTO> $frames Numbered initial publication prefix on one writer */
    private function assertBootstrap(array $frames): void
    {
        self::assertCount(4, $frames);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        self::assertSame([PeerTopicName::Membership, 1], [$frames[0]->topic, $frames[0]->version]);
        self::assertInstanceOf(PeerFreezePartDTO::class, $frames[1]);
        self::assertSame([1, PeerFreezePartDTO::SNAPSHOT, 0, true], [$frames[1]->version, $frames[1]->kind, $frames[1]->part, $frames[1]->last]);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $frames[2]);
        self::assertSame([PeerTopicName::Membership, 2], [$frames[2]->topic, $frames[2]->version]);
        self::assertEquals(PeerSourceInterestFrames::snapshot([], []), $frames[3]);
    }

    /**
     * @param PeerLink $link Endpoint whose three independent prefixes are observed
     * @param int $received Last accepted inbound position
     * @param int $written Last outbound position taken by the writer
     * @param int $acknowledged Last outbound position acknowledged by the peer
     */
    private function assertControlPositions(PeerLink $link, int $received, int $written, int $acknowledged): void
    {
        $session = $link->nodeSession()->session;
        self::assertSame([$received, $written, $acknowledged],
            [$session->receivedThrough(), $session->writtenThrough(), $session->counters()->acknowledged]);
    }

    /**
     * @param list<PeerDTO> $expected Replay material under the original positions
     * @param list<PeerDTO> $actual Frames the new writer emitted
     * @param int $ack Receive position when this writer sent its replay
     */
    private function assertReplay(array $expected, array $actual, int $ack): void
    {
        $frames = [];
        foreach ($actual as $frame) {
            if ($frame instanceof PeerSessionAckDTO) {
                self::assertSame($ack, $frame->acknowledged);
            } else {
                $frames[] = $frame;
            }
        }
        self::assertEquals($expected, $frames, 'The replacement replays only the original session frames');
    }

    /**
     * @param PeerServer $server Real owner
     * @param string $local Certified local identity
     * @param string $remote Certified remote identity
     * @param bool $dialer Protocol direction
     * @return array{PeerLink, Socket} Endpoint and relay socket
     */
    private function link(PeerServer $server, string $local, string $remote, bool $dialer): array
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        foreach ($pair as $socket) {
            socket_set_nonblock($socket);
            $this->sockets[] = $socket;
        }
        $link = new PeerLink($pair[0], $server, NodeIdentity::of($local, $local, NodeRole::Master, []), dialer: $dialer,
            transport: new NamedPeerTestTransport($pair[0], $remote));
        new ReflectionMethod(PeerServer::class, 'addClient')->invoke($server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($server, $link);
        return [$link, $pair[1]];
    }

    /**
     * @param array{PeerLink, Socket} $from Sending endpoint
     * @param array{PeerLink, Socket} $to Receiving endpoint
     * @param ?Closure(Closure(): void): void $read Turn for the receiving node to parse its input
     * @return list<PeerDTO> Complete decoded frames, with the same bytes delivered to the actual parser
     */
    private function relay(array $from, array $to, ?Closure $read = null): array
    {
        $lines = $this->takeLines($from);
        $this->readLines($to, $lines, $read);
        return array_map(PeerDTO::fromWire(...), $lines);
    }

    /**
     * @param array{PeerLink, Socket} $sender Writer that resumes the snapshot
     * @param array{PeerLink, Socket} $reader Recipient that supplies the next-part credit
     * @param RtSyncStreamFrame $part Previous part on this stream
     * @param Closure(Closure(): void): void $read Turn to apply the next part
     * @return RtSyncStreamFrame Next part on the same position of the same stream
     */
    private function relayNextPart(array $sender, array $reader, RtSyncStreamFrame $part, Closure $read): RtSyncStreamFrame
    {
        $credits = $this->relay($reader, $sender);
        self::assertContainsEquals(
            new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Next)),
            $credits,
        );
        $rest = $this->relay($sender, $reader, $read);
        self::assertCount(1, $rest);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $rest[0]);
        $next = $rest[0]->frame;
        self::assertSame([$part->streamId, $part->sequence, $part->part + 1], [$next->streamId, $next->sequence, $next->part]);
        return $next;
    }

    /**
     * @param array{PeerLink, Socket} $from Sending endpoint
     * @return list<PeerDTO> Entire decoded output, without a consumer applying the snapshot
     */
    private function take(array $from): array
    {
        return array_map(PeerDTO::fromWire(...), $this->takeLines($from));
    }

    /**
     * @param array{PeerLink, Socket} $from Sending endpoint
     * @return list<string> Complete lines retaining their transport metadata
     */
    private function takeLines(array $from): array
    {
        $bytes = PeerTestSession::drainWriter(...$from);
        return $bytes === '' ? [] : explode("\n", rtrim($bytes, "\n"));
    }

    /**
     * @param array{PeerLink, Socket} $to Receiving endpoint
     * @param list<string> $lines Lines from its peer
     * @param ?Closure(Closure(): void): void $read Turn for the receiving node to parse its input
     */
    private function readLines(array $to, array $lines, ?Closure $read): void
    {
        if ($lines === []) {
            return;
        }
        $bytes = implode("\n", $lines) . "\n";
        self::assertSame(strlen($bytes), socket_write($to[1], $bytes));
        $deliver = static fn () => PeerTestSession::readAvailable($to[0]);
        if ($read === null) {
            $deliver();
        } else {
            $read($deliver);
        }
    }

    /**
     * @param SourceReaderMap $map Actual endpoint reader ledger
     * @param string $holder Certified reporter
     * @param list<string> $rt Expected complete runtime half
     * @param list<string> $db Expected complete database half
     */
    private function assertReport(SourceReaderMap $map, string $holder, array $rt, array $db): void
    {
        self::assertSame($rt, $map->collections(SourceChange::KIND_RT));
        self::assertSame($db, $map->collections(SourceChange::KIND_DB));
        foreach ($rt as $key) {
            self::assertTrue($map->holds($holder, SourceChange::KIND_RT, $key));
        }
        foreach ($db as $key) {
            self::assertTrue($map->holds($holder, SourceChange::KIND_DB, $key));
        }
    }

    /**
     * @param EventLoop $loop Actual native callback owner
     * @param ReaderRepairManager $manager Actual source FIFO owner
     * @param WorkerSourceInterestDTO $report Complete worker report
     */
    private function nativeReport(EventLoop $loop, ReaderRepairManager $manager, WorkerSourceInterestDTO $report): void
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        $loop->registerRead($pair[0], static function () use ($manager, $report, $pair): void {
            socket_read($pair[0], 1);
            $manager->getAgentManagerDaemon()->handleSourceInterest($report, 3);
        });
        try {
            socket_write($pair[1], 'x');
            $loop->runOnce();
        } finally {
            $loop->unregister($pair[0]);
            socket_close($pair[0]);
            socket_close($pair[1]);
        }
    }

    /**
     * @param ScriptedPeerNetwork $network Network of the snapshot sender and its reader
     * @param EventLoop $loop Native loop supplying the reader's dispatch ticket
     * @param ?Closure(): float $rtSnapshotNow Controlled RT answer clock of the reader
     * @return ReaderRepairManager Actual source FIFO with a worker reading the fixture collection
     */
    private function scriptedReader(ScriptedPeerNetwork $network, EventLoop $loop, ?Closure $rtSnapshotNow = null): ReaderRepairManager
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        foreach (['a', 'b'] as $node) {
            $runtime = new DaemonManagerRtSyncPeerTestRtContext();
            $runtime->configure();
            $network->addNode($node, router: new SignalRouter(), rt: $runtime, rtSnapshotNow: $node === 'b' ? $rtSnapshotNow : null);
        }
        $reader = new ReaderRepairManager();
        $network->within('b', function () use ($network, $reader, $loop, $collection): void {
            $reader->getAgentManagerDaemon()->handleSourceInterest(new WorkerSourceInterestDTO([$collection], [], 1), 0);
            $reader->getAgentManagerDaemon()->rtCopyConfirmation()->announce([$collection], [], null);
            PeerSourceInterestFrames::publish($network->server('b'), [$collection], []);
            Hilos::$cluster->registerRtSyncSink($reader);
            new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($reader, $loop);
            $network->registerMaster('b', $reader);
            $this->phase($reader, 'attachSignalDispatchEventLoop');
        });
        return $reader;
    }

    /**
     * @param ReaderRepairManager $manager Actual source FIFO owner
     * @param bool $refreshRtShare Whether this walk pumps the RT stream before yielding to the scripted network
     */
    private function drainManager(ReaderRepairManager $manager, bool $refreshRtShare = false): void
    {
        $work = $refreshRtShare ? new ReflectionProperty(DaemonManager::class, 'rtWork')->getValue($manager) : null;
        for ($portion = 0; $portion < 4096 && $this->phase($manager, 'hasRunnableSignalDispatch'); ++$portion) {
            $work?->beginPass();
            $this->phase($manager, 'dispatchSignals');
        }
        self::assertFalse($this->phase($manager, 'hasRunnableSignalDispatch'));
    }

    /**
     * @param ReaderRepairManager $manager Actual guarded master
     * @param string $method Existing phase
     * @return mixed Phase outcome
     */
    private function phase(ReaderRepairManager $manager, string $method): mixed
    {
        return new ReflectionMethod(DaemonManager::class, $method)->invoke($manager);
    }
}

/** Uses the real transport and all inherited source/snapshot phases. */
final class ReaderRepairManager extends DaemonManager
{
    /** @var ?Closure(): void What happens on this node once, as a staging asks for its first work on a snapshot's rows */
    public ?Closure $staging = null;
    /** @var ?Closure(): void What happens once when a committed ownership transition offers its areas */
    public ?Closure $offering = null;
    /** @var ?Closure(PeerNodeSession): void What this master observes on admission of an incoming offer */
    public ?Closure $receivingOffer = null;
    /** @var ?Closure(PeerNodeSession, PeerSourceInterestAnsweredDTO): void What this master observes when a source answer is released */
    public ?Closure $receivingSourceAnswer = null;

    /**
     * @param PeerNodeSession $session Exact source of the released answer
     * @param PeerSourceInterestAnsweredDTO $answer Version or repair disposition seen by this master
     * @param ?SignalDispatch $origin Causal FIFO operation
     */
    public function noteSourceInterestAnswered(PeerNodeSession $session, PeerSourceInterestAnsweredDTO $answer, ?SignalDispatch $origin = null): void
    {
        $this->receivingSourceAnswer?->__invoke($session, $answer);
        parent::noteSourceInterestAnswered($session, $answer, $origin);
    }

    /**
     * @param ?RtSyncMesh $mesh Current snapshot transport
     * @param PeerNodeSession $session Exact reader being offered areas
     * @param ?list<string> $onlyCollectionKeys Restricted offer, absent for all collections
     * @param ?SignalDispatch $origin Causal operation of the offer
     */
    protected function sendRtSnapshotsToNode(
        ?RtSyncMesh $mesh, PeerNodeSession $session, ?array $onlyCollectionKeys = null, ?SignalDispatch $origin = null,
    ): void {
        $offering = $this->offering;
        $this->offering = null;
        $offering?->__invoke();
        parent::sendRtSnapshotsToNode($mesh, $session, $onlyCollectionKeys, $origin);
    }

    /**
     * @param PeerNodeSession $session Holder session arriving at the master
     * @param string $originNodeId Node that wrote the offered rows
     * @param string $collectionKey Collection being topped up
     * @param array<string, array<string, mixed>> $rows Offered rows keyed by id
     * @param ?SignalDispatch $origin Causal operation, if any
     */
    public function applyRemoteRtReplicaOffer(
        PeerNodeSession $session, string $originNodeId, string $collectionKey, array $rows, ?SignalDispatch $origin = null,
    ): void {
        $this->receivingOffer?->__invoke($session);
        parent::applyRemoteRtReplicaOffer($session, $originNodeId, $collectionKey, $rows, $origin);
    }

    /**
     * Stages a snapshot as the master does, letting {@see $staging} happen once meanwhile.
     *
     * @param string $originNodeId Id of the node at the other end of the link
     * @param RtSyncStreamSnapshot $snapshot Snapshot at its head
     * @param Closure(bool): void $settled The stream's answer
     * @param Closure(): void $recover Lifts the link's holds of the collection
     * @param Closure(bool): bool $askAgain Asks the node for another snapshot
     * @param ?SignalDispatch $origin Causal operation, or null for an independent fact
     * @return Generator<int, RtWork, int, void> The staging
     */
    public function stageRemoteRtSnapshot(
        string $originNodeId,
        RtSyncStreamSnapshot $snapshot,
        Closure $settled,
        Closure $recover,
        Closure $askAgain,
        ?SignalDispatch $origin = null,
    ): Generator {
        $staging = parent::stageRemoteRtSnapshot($originNodeId, $snapshot, $settled, $recover, $askAgain, $origin);
        $act = $this->staging;
        while ($staging->valid()) {
            $work = $staging->current();
            if ($act !== null && $work instanceof RtWork && $work->bytes > 0) {
                $act();
                $act = null;
            }
            $staging->send(yield $work);
        }
    }

    /** @return SignalRouter Ordinary source router */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /** @return AgentManagerDaemon Existing inert worker-report fixture */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new ReaderNativeAgents();
    }
}
