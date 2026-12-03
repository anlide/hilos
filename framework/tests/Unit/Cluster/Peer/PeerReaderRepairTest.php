<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Closure;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDrainDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerReadyAckDTO;
use Hilos\Cluster\Peer\DTO\PeerReadyDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerRtClaimsDTO;
use Hilos\Cluster\Peer\DTO\PeerRtReplicaOfferDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSnapshotRequestDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestAnsweredDTO;
use Hilos\Cluster\Peer\DTO\PeerSourceInterestDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceReaderMap;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\RtSnapshot;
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
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Tests\Unit\DaemonManagerRtSyncPeerTestRtContext;
use Hilos\Tests\Unit\ReaderNativeAgents;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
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

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testOnlineReplacementRepairsBothDirectionsWithFreshCompleteReports(bool $empty, bool $preparing): void
    {
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        // L1 was dialed by B; the preferred L2 is dialed by A.
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $initial = $empty ? ['retired'] : [];
        $a->announceSourceInterest($initial, $initial, 1);
        $b->announceSourceInterest($initial, $initial, 1);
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
        $a->announceSourceInterest($rt, $db, 2);
        $b->announceSourceInterest($rt, $db, 2);
        self::assertEquals([new PeerSessionAckDTO(2), new PeerSourceInterestDTO('node-a', $rt, $db, 2)], $this->relay($oldA, $oldB));
        self::assertEquals([new PeerSourceInterestDTO('node-b', $rt, $db, 2), new PeerSessionAckDTO(3)], $this->relay($oldB, $oldA));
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

        [$newA, $newB] = $this->connect($a, $b, true, $rt, $db);
        foreach ($queues as $queue) {
            self::assertCount(0, $queue, 'The repeat on the new link waits behind the old link\'s drain marker');
        }
        $this->readOldDrain($oldB, $oldA, $newA);
        $this->readOldDrain($oldA, $oldB, $newB);
        foreach ($oldCursors as $cursor) {
            $cursor->runPortion(256);
            self::assertFalse($cursor->hasWork());
        }
        $this->assertReport($mapA, 'node-b', $initial, $initial);
        $this->assertReport($mapB, 'node-a', $initial, $initial);
        // Only actual new-link reports may publish the replacement's reader map.
        foreach ($queues as $queue) {
            self::assertCount(1, $queue, 'Each endpoint must receive one fresh replacement report without a union change');
            $delivery = $queue->dequeue();
            $cursor = new SignalDispatch(null, static fn(): Generator => $delivery);
            $cursor->runPortion(256);
            self::assertFalse($cursor->hasWork());
        }
        $this->assertReport($mapA, 'node-b', $rt, $db);
        $this->assertReport($mapB, 'node-a', $rt, $db);
        foreach ([[$a, $newA], [$b, $newB]] as [$server, $route]) {
            $server->streamRtSnapshotToNode($server === $a ? 'node-b' : 'node-a', $empty ? 'retired' : 'rows', RtSnapshotScope::whole(), false);
            $frames = $this->take($route);
            self::assertEquals(new PeerSessionAckDTO(4), array_shift($frames));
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

    /**
     * The owner's answer to the reader's announcement waits behind a snapshot whose next part the old
     * link never wrote: the replacement leaves it where it stands in the session's stream, and it goes
     * to the new link behind the snapshot it waited for. The reader's repeat on the new link is an
     * ordinary announcement either way: it names nothing new, hands nothing over, and its answer takes
     * its turn behind the same snapshot. What the old link did write and the reader did not confirm is
     * written again in the order the old link wrote it.
     *
     * @param bool $waiting Whether the snapshot ahead of the answer spans several parts, so the answer waits
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAReplacementKeepsAWaitingAnswerInItsPlaceAndItsRepeatIsAnsweredOrdinarily(bool $waiting): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$a]);
        $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $name = $waiting ? str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES) : 'small';
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => $name], 's1' => ['id' => 's1', 'name' => $name]]);
        Hilos::$cluster->registerRtSyncSink($owner);
        $a->announceSourceInterest([$collection], [], 2);
        $b->announceSourceInterest([$collection], [], 2);
        $this->take($oldA);

        $this->relay($oldB, $oldA);
        $before = $this->take($oldA);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $before[0], 'The snapshot of the area goes ahead of the answer');
        $queue = new SplQueue();
        $binding = static function (Closure $delivery) use ($queue): void {
            $queue->enqueue($delivery(SignalDispatcherFixture::direct()));
        };
        $a->setSourceInterestDelivery($binding);
        $answer = new PeerSourceInterestAnsweredDTO('node-a', 2);
        $claims = new PeerRtClaimsDTO('node-a', [new PeerRtClaimEntry('owner', 'owner', null, [$collection])]);
        $written = [new PeerSourceInterestDTO('node-a', [$collection], [], 2), $before[0]];
        if (!$waiting) {
            array_push($written, $answer, $claims);
        }
        $new = $this->connect($a, $b, true, [$collection], [], $written);
        $drained = $this->take($oldA);
        self::assertCount(0, $queue, 'The repeat on the new link waits behind the old link\'s drain marker');
        $this->readOldDrain($oldB, $oldA, $new[0]);
        self::assertCount(1, $queue, 'The repeat on the new link waits for its delivery');
        $delivery = $queue->dequeue();
        $cursor = new SignalDispatch(null, static fn(): Generator => $delivery);
        $cursor->runPortion(256);
        $after = $this->take($new[0]);
        $a->removeSourceInterestDelivery($binding);

        self::assertEquals(new PeerSessionAckDTO(3), array_shift($after));
        $answers = static fn (array $frames): array => array_values(array_filter(
            $frames,
            static fn (PeerDTO $frame): bool => $frame instanceof PeerSourceInterestAnsweredDTO,
        ));
        self::assertInstanceOf(PeerDrainDTO::class, $drained[array_key_last($drained)]);
        if (!$waiting) {
            self::assertEquals([$answer], $answers($before));
            self::assertEquals([$answer], $after, 'The repeat hands nothing over and is answered at once');
            return;
        }
        self::assertSame([], $answers($before), 'The answer waits behind the snapshot\'s next part');
        self::assertSame([], $answers($drained), 'The old link does not write it');
        self::assertSame([], $after, 'The repeat hands nothing over, and its answer waits behind the same snapshot');
        $stream = $new[0][0]->rtSyncStream();
        $part = $before[0]->frame;
        $rest = [];
        while (!$part->final) {
            $stream->receive(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Next));
            $rest = $this->take($new[0]);
            $next = array_shift($rest);
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $next, 'The snapshot goes on on the new link');
            self::assertSame([$part->streamId, $part->sequence, $part->part + 1],
                [$next->frame->streamId, $next->frame->sequence, $next->frame->part], 'From the part it stood at');
            $part = $next->frame;
        }
        self::assertEquals([$answer, $claims, $answer], $rest,
            'What waited behind the snapshot follows its last part in its order, the answer to the repeat last');
    }

    /**
     * The link is replaced while an accepted delta waits in the session's stream, alone or behind a
     * snapshot that is queued, cut, or one part in. The stream is the same one on the new link: the
     * snapshot goes on from where it stood, under its own position and cut, the interest answer and
     * the delta follow it in their places, and the delta outlives its source's ownership of the area.
     * The reader's repeat names nothing new and recovers nothing, and the delta's wait ends with its
     * own answer.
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
        $a->announceSourceInterest([$collection], [], 2);
        $b->announceSourceInterest([$collection], [], 2);
        $this->relay($oldA, $oldB);
        $this->relay($oldB, $oldA);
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
        $this->take($oldA);
        $stream = $oldA[0]->rtSyncStream();
        if ($stage !== null) {
            $stream->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-a');
            $a->sendSourceInterestAnswered('node-b', 2);
        }
        if ($stage === 1) {
            self::assertTrue($stream->pump(new RtWorkBudget(128, 4096)));
        } elseif ($stage === 2) {
            while ($stream->pump(new RtWorkBudget())) {
            }
        }
        $before = $this->take($oldA);
        self::assertCount($stage === 2 ? 1 : 0, $before);
        if ($stage === 2) {
            self::assertFalse($before[0]->frame->final, 'Only the snapshot\'s head and first rows went out');
        }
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
        // The part the reader did not confirm is written again; nothing else of the stream moves.
        $new = $this->connect($a, $b, true, [$collection], [], $before);
        self::assertSame($stream, $new[0][0]->rtSyncStream(), 'The stream belongs to the session, not to its link');
        self::assertCount(0, $queue, 'The repeat on the new link waits behind the old link\'s drain marker');
        $this->readOldDrain($oldB, $oldA, $new[0]);
        self::assertCount(1, $queue, 'The repeated interest waits for its delivery');
        $closed = [$oldA[0]->getSocket(), $oldB[0]->getSocket()];
        $oldA[0]->close();
        $oldB[0]->close();
        $this->sockets = array_values(array_filter($this->sockets, static fn (Socket $socket): bool => !in_array($socket, $closed, true)));
        $isPart = static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSyncStreamDTO;
        $written = [];
        while (true) {
            while ($stream->pump(new RtWorkBudget())) {
            }
            array_push($written, ...$this->take($new[0]));
            $parts = array_values(array_filter([...$before, ...$written], $isPart));
            $last = $parts[array_key_last($parts)]->frame;
            if ($last->final) {
                break;
            }
            $stream->receive(RtSyncStreamFrame::ack($last->streamId, $last->sequence, $last->part, RtSyncStreamStatus::Next));
        }
        self::assertEquals(new PeerSessionAckDTO(3), array_shift($written));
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
            self::assertEquals(new PeerSourceInterestAnsweredDTO('node-a', 2), $written[count($written) - 2],
                'The interest answer keeps its place: behind the snapshot and ahead of the delta');
        }

        $agents->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'fresh base']]);
        $delivery = $queue->dequeue();
        $cursor = new SignalDispatch(null, static fn(): Generator => $delivery);
        $cursor->runPortion(256);
        self::assertFalse($cursor->hasWork());
        $a->removeSourceInterestDelivery($binding);
        while ($stream->pump(new RtWorkBudget())) {
        }
        $repeated = $this->take($new[0]);
        self::assertSame([], array_filter($repeated, $isPart), 'The repeat names nothing new: no snapshot recovers what was never lost');
        self::assertEquals([new PeerSourceInterestAnsweredDTO('node-a', 2)], array_values(array_filter(
            $repeated, static fn (PeerDTO $frame): bool => $frame instanceof PeerSourceInterestAnsweredDTO,
        )));
        self::assertFalse($answered, 'Neither the replacement nor the repeat answers the delta');
        if ($stage !== null) {
            $stream->receive(RtSyncStreamFrame::ack($stream->streamId, 1, count($parts) - 1, RtSyncStreamStatus::Applied));
            self::assertFalse($answered, 'The snapshot\'s answer is not the delta\'s');
        }
        $stream->receive(RtSyncStreamFrame::ack($stream->streamId, $delta->sequence, 0, RtSyncStreamStatus::Applied));
        self::assertTrue($answered, 'The delta\'s own answer ends its wait, on whichever link it comes');
    }

    /**
     * The owner's snapshot the reader asked for is one part in when the link is replaced, with an
     * earlier snapshot still unconfirmed: both parts are written again among the session's own frames
     * in the order the old link wrote them, the snapshot goes on on the new link from the part it
     * stood at, and the reader's repeat of its announcement hands nothing over - its answer follows
     * the snapshot's last part.
     */
    public function testASnapshotBegunOnTheOldLinkGoesOnOnTheNewOneAndTheRepeatHandsNothingOver(): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$oldA, $oldB] = $this->connect($a, $b, false);
        $owner = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($owner, [$a]);
        $owner->getAgentManagerDaemon()->handleRtSourceRegistered(new WorkerRtSourceRegisteredDTO('owner', [$collection]));
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'small']]);
        Hilos::$cluster->registerRtSyncSink($owner);
        $a->announceSourceInterest([$collection], [], 2);
        $b->announceSourceInterest([$collection], [], 2);
        $this->take($oldA);
        $this->relay($oldB, $oldA);
        $answer = new PeerSourceInterestAnsweredDTO('node-a', 2);
        $answers = static fn (array $frames): array => array_values(array_filter(
            $frames,
            static fn (PeerDTO $frame): bool => $frame instanceof PeerSourceInterestAnsweredDTO,
        ));
        $first = $this->take($oldA);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $first[0]);
        self::assertEquals([$answer], $answers($first), 'The announcement is answered on the old link');

        $name = str_repeat('x', RtSyncStreamFrame::MAX_PART_BYTES);
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => $name], 's1' => ['id' => 's1', 'name' => $name]]);
        $oldB[0]->nodeSession()->requestRtSnapshot($collection);
        $this->relay($oldB, $oldA);
        $asked = $this->take($oldA);
        self::assertEquals(new PeerSessionAckDTO(3), array_pop($asked));
        self::assertCount(1, $asked);
        self::assertInstanceOf(PeerRtSyncStreamDTO::class, $asked[0]);
        self::assertFalse($asked[0]->frame->final, 'The snapshot asked for waits for its next part');
        $queue = new SplQueue();
        $binding = static function (Closure $delivery) use ($queue): void {
            $queue->enqueue($delivery(SignalDispatcherFixture::direct()));
        };
        $a->setSourceInterestDelivery($binding);
        $new = $this->connect($a, $b, true, [$collection], [], [
            new PeerSourceInterestDTO('node-a', [$collection], [], 2),
            $first[0],
            $answer,
            new PeerRtClaimsDTO('node-a', [new PeerRtClaimEntry('owner', 'owner', null, [$collection])]),
            $asked[0],
        ]);
        self::assertCount(0, $queue, 'The repeat on the new link waits behind the old link\'s drain marker');
        $this->readOldDrain($oldB, $oldA, $new[0]);
        self::assertCount(1, $queue, 'The repeat on the new link waits for its delivery');
        $delivery = $queue->dequeue();
        $cursor = new SignalDispatch(null, static fn(): Generator => $delivery);
        $cursor->runPortion(256);
        $after = $this->take($new[0]);
        $a->removeSourceInterestDelivery($binding);

        self::assertEquals([new PeerSessionAckDTO(4)], $after, 'The repeat hands nothing over, and its answer waits behind the snapshot');
        $stream = $new[0][0]->rtSyncStream();
        $part = $asked[0]->frame;
        $rest = [];
        while (!$part->final) {
            $stream->receive(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Next));
            $rest = $this->take($new[0]);
            $next = array_shift($rest);
            self::assertInstanceOf(PeerRtSyncStreamDTO::class, $next, 'The snapshot goes on on the new link');
            self::assertSame([$part->streamId, $part->sequence, $part->part + 1],
                [$next->frame->streamId, $next->frame->sequence, $next->frame->part], 'From the part it stood at');
            $part = $next->frame;
        }
        self::assertEquals([$answer], $rest, 'The answer to the repeat follows the snapshot\'s last part');
    }

    /**
     * The owner reads the reader's request for one more snapshot on the old link, and its work waits in
     * the owner's FIFO while the link is replaced: the work finds the node's session the one it began
     * under, so the snapshot is cut and goes to the new link by the session's stream. The reader's
     * repeat of its announcement hands nothing over and is only answered - behind that snapshot in
     * either order: read once the request's work ran, or read ahead of it, when its answer takes its
     * turn in the owner's FIFO behind the work queued before it.
     *
     * @param bool $repeatReadFirst Whether the repeat is read while the request's work still waits in the FIFO
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAHandOverThatFoundItsLinkReplacedGoesOnByTheSessionAndTheRepeatHandsNothingOver(bool $repeatReadFirst): void
    {
        $collection = DaemonManagerRtSyncPeerTestRtContext::ROWS;
        $a = $this->server('node-a');
        $b = $this->server('node-b');
        [$oldA, $oldB] = $this->connect($a, $b, false);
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
            $a->announceSourceInterest([$collection], [], 2);
            $b->announceSourceInterest([$collection], [], 2);
            $this->take($oldA);
            $this->relay($oldB, $oldA);
            $this->drainManager($owner);
            $answer = new PeerSourceInterestAnsweredDTO('node-a', 2);
            $first = $this->take($oldA);
            $handedOver = array_values(array_filter($first, $isPart));
            self::assertCount(1, $handedOver);
            self::assertContainsEquals($answer, $first, 'The announcement is answered on the old link');

            $busy = true;
            SignalDispatcherFixture::queue($owner, static function () use (&$busy): Generator {
                // Work of the FIFO ahead of the request's, still going when the link is replaced.
                while ($busy) {
                    yield;
                }
            });
            $oldB[0]->nodeSession()->requestRtSnapshot($collection);
            $this->relay($oldB, $oldA);
            self::assertEquals([new PeerSessionAckDTO(3)], $this->take($oldA), 'The work of the request waits in the FIFO');
            $new = $this->connect($a, $b, true, [$collection], [], [
                new PeerSourceInterestDTO('node-a', [$collection], [], 2),
                $handedOver[0],
                $answer,
                new PeerRtClaimsDTO('node-a', [new PeerRtClaimEntry('owner', 'owner', null, [$collection])]),
            ]);
            if ($repeatReadFirst) {
                // The repeat is read behind the old link's drain marker, the request's work still waiting ahead of it.
                $this->readOldDrain($oldB, $oldA, $new[0]);
                $after = $this->take($new[0]);
                $busy = false;
                $this->drainManager($owner);
                $worked = $this->take($new[0]);
                // The last frame the FIFO wrote stands for the repeat's answer; everything ahead of it is the request's.
                $asked = array_slice($worked, 0, -1);
                $after = [...$after, ...array_slice($worked, -1)];
            } else {
                // The request's work runs with the link replaced and the reader's repeat not read yet.
                $busy = false;
                $this->drainManager($owner);
                $asked = $this->take($new[0]);
                $this->readOldDrain($oldB, $oldA, $new[0]);
                $this->drainManager($owner);
                $after = $this->take($new[0]);
            }
            $old = $this->take($oldA);
        } finally {
            $this->phase($owner, 'discardSignalDispatch');
            $loop->close();
        }

        self::assertSame([], array_filter($old, $isPart), 'Nothing of the request goes to the old link');
        $asked = array_values(array_filter($asked, $isPart));
        self::assertCount(1, $asked, 'The same session is the request\'s route still: its snapshot goes to the new link');
        self::assertSame([$handedOver[0]->frame->streamId, $handedOver[0]->frame->sequence + 1],
            [$asked[0]->frame->streamId, $asked[0]->frame->sequence], 'By the stream the first snapshot went by');
        $decoder = new RtSyncStreamDecoder();
        RtWorkDriver::runSynchronously($decoder->feed($asked[0]->frame->data));
        self::assertSame($collection, RtWorkDriver::runSynchronously(RtSyncStreamSnapshot::read($decoder))->collectionKey);
        self::assertEquals(new PeerSessionAckDTO(4), array_shift($after));
        self::assertEquals([$answer], $after,
            'The repeat owes no hand-over: it is answered behind the snapshot the reader asked for, and nothing else is written');
    }

    /**
     * The reader's staging of a snapshot that came on the old link is canceled by a write of its area
     * here once the link was replaced: the snapshot is refused and asked for again on the new link -
     * the old one drains and writes nothing more - and the copy awaits the owner once more, under an
     * announcement made behind the request. With no link to the owner left, nothing is asked, and
     * nothing is to come.
     */
    public function testASnapshotCanceledOnceItsLinkWasReplacedIsAskedForOnTheNewLink(): void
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
        $runtime = new DaemonManagerRtSyncPeerTestRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        RtSnapshot::replace($collection, ['s0' => ['id' => 's0', 'name' => 'Ada'], 's1' => ['id' => 's1', 'name' => 'Grace']]);
        $reader = new ReaderRepairManager();
        new ReflectionProperty(DaemonManager::class, 'servers')->setValue($reader, [$b]);
        $confirmation = $reader->getAgentManagerDaemon()->rtCopyConfirmation();
        $confirmation->awaitPeers(true);
        $confirmation->announce([], []);
        $announcement = $confirmation->announce([$collection], [$collection]);
        $confirmation->addressed($announcement, ['node-a']);
        $a->announceSourceInterest([$collection], [], 2);
        $b->announceSourceInterest([$collection], [], $announcement);
        $this->take($oldA);
        $this->take($oldB);
        $oldA[0]->rtSyncStream()->sendSnapshot($collection, RtSnapshotScope::whole(), 'node-a');
        $snapshot = $this->relay($oldA, $oldB);
        self::assertCount(1, $snapshot);
        // The reader took the snapshot and has not applied it: its part is written again, and read in silence.
        $new = $this->connect($a, $b, true, [$collection], [],
            [new PeerSourceInterestDTO('node-a', [$collection], [], 2), $snapshot[0]],
            [new PeerSourceInterestDTO('node-b', [$collection], [], $announcement)],
        );
        Hilos::$cluster->registerRtSyncSink($reader);
        $reader->staging = static function () use ($runtime): void {
            $runtime->rows->remove('s1');
        };

        $stream = $new[1][0]->rtSyncStream();
        self::assertSame([$stream, $stream], $woken, 'The session\'s one stream is woken by the snapshot, then by its new writer');
        $reader->wakeRtSyncStream($stream);

        $part = $snapshot[0]->frame;
        self::assertEquals([
            new PeerRtSyncStreamDTO(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part, RtSyncStreamStatus::Refused)),
            new PeerRtSnapshotRequestDTO('node-b', $collection),
            new PeerSourceInterestDTO('node-b', [$collection], [], $announcement + 1),
        ], $this->take($new[1]), 'Answered and asked for on the new link, and announced behind the request');
        self::assertSame([], array_filter($this->take($oldB), static fn (PeerDTO $frame): bool => $frame instanceof PeerRtSnapshotRequestDTO),
            'The old link asks nothing');
        self::assertTrue($confirmation->isAwaited($collection), 'The copy awaits the owner once more');
        // The new link goes too; its socket is left to the tear-down.
        new ReflectionMethod(PeerLink::class, 'onClose')->invoke($new[1][0]);
        self::assertFalse($b->requestRtSnapshotAgain('node-a', $collection, false), 'Without a link to the owner nothing is to come');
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
            Hilos::$rt = $runtime;
            Hilos::$cluster->registerRtSyncSink($reader);
            $earlyOffers = $this->relay($routeB, $routeA);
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
            Hilos::$rt = $runtime;
            Hilos::$cluster->registerRtSyncSink($reader);
            $answers = $this->relay($routeB, $routeA);
            $this->drainManager($reader);
            // The copy waited for the partial owner's answer, and no snapshot came with it: an owner
            // short of an operation hands nothing over, so the holders are asked once it is confirmed.
            Hilos::$rt = $remoteRuntime;
            Hilos::$cluster->registerRtSyncSink($owner);
            $query = $this->relay($routeA, $routeB);
            Hilos::$rt = $runtime;
            Hilos::$cluster->registerRtSyncSink($reader);
            $offers = $this->relay($routeB, $routeA);
            $this->drainManager($reader);
            self::assertSame(['x' => ['id' => 'x', 'name' => 'v1']], RtSnapshot::rows($collection),
                'The query after the fresh interest must obtain the update that the old interest filtered');
            self::assertEquals([new PeerSessionAckDTO(1), new PeerSourceInterestDTO('node-a', ['old'], ['old-db'], 1)], $first,
                'A collection whose copy waits for the answer is not asked about on the move');
            $claims = new PeerRtClaimsDTO('node-b', [
                new PeerRtClaimEntry('update-owner', 'update-owner', null, [$collection], [$collection]),
            ]);
            self::assertEquals([new PeerSourceInterestAnsweredDTO('node-b', 1), $claims], $earlyOffers,
                'The partial owner answers, and announces its claim without a future-scope row');
            self::assertEquals([
                new PeerSessionAckDTO(3),
                new PeerRtSnapshotQueryDTO('node-a', ['old']),
                new PeerSourceInterestDTO('node-a', [$collection], ['future-db'], 2),
            ], $second);
            self::assertEquals([new PeerSourceInterestAnsweredDTO('node-b', 2), $claims], $answers,
                'Its automatic whole hand-over remains empty');
            self::assertEquals([new PeerSessionAckDTO(5), new PeerRtSnapshotQueryDTO('node-a', [$collection])], $query,
                'The query waits for its own interest and for the answer to it');
            self::assertEquals([new PeerRtReplicaOfferDTO('node-b', $collection, ['x' => ['id' => 'x', 'name' => 'v1']])], $offers,
                'The partial owner answers the query');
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
        parent::tearDown();
    }

    /**
     * @param string $nodeId Local endpoint
     * @return PeerServer Real server with the usual marker and identity validation
     */
    private function server(string $nodeId): PeerServer
    {
        return new PeerServer('127.0.0.1', 0, NodeIdentity::of($nodeId, $nodeId, NodeRole::Master, []), [],
            PeerTestTls::unread(), PeerTestMarkers::shared());
    }

    /**
     * @param PeerServer $a First endpoint
     * @param PeerServer $b Second endpoint
     * @param bool $replacement Whether the preferred A-dialed duplicate replaces B's stream
     * @param list<string> $rt Last complete writer RT values
     * @param list<string> $db Last complete writer DB values
     * @param list<PeerDTO> $beforeRepairA Exact replay and transferred frames before A's fresh repair
     * @param list<PeerDTO> $beforeRepairB Exact replay before B's fresh repair
     * @return array{array{PeerLink, Socket}, array{PeerLink, Socket}} Independent sockets, relayed byte for byte
     */
    private function connect(
        PeerServer $a,
        PeerServer $b,
        bool $replacement,
        array $rt = [],
        array $db = [],
        array $beforeRepairA = [],
        array $beforeRepairB = [],
    ): array {
        $first = $this->link($a, 'node-a', 'node-b', $replacement);
        $second = $this->link($b, 'node-b', 'node-a', !$replacement);
        [$dialer, $acceptor] = $replacement ? [$first, $second] : [$second, $first];
        $dialer[0]->startHandshake();
        $hello = $this->relay($dialer, $acceptor);
        self::assertCount(1, $hello);
        self::assertInstanceOf(PeerHelloDTO::class, $hello[0]);
        $welcome = $this->relay($acceptor, $dialer);
        self::assertCount(1, $welcome, 'No repair frame may precede ready');
        self::assertInstanceOf(PeerWelcomeDTO::class, $welcome[0]);
        self::assertEquals([new PeerReadyDTO($replacement)], $this->relay($dialer, $acceptor));
        $ack = $this->relay($acceptor, $dialer);
        self::assertEquals(new PeerReadyAckDTO(true), $ack[0]);
        if ($replacement) {
            self::assertEquals([new PeerReadyAckDTO(true), ...$beforeRepairB, new PeerSourceInterestDTO('node-b', $rt, $db, 2)], $ack,
                'Replay precedes the fresh complete repair, without roster or full hand-over');
            self::assertEquals([...$beforeRepairA, new PeerSourceInterestDTO('node-a', $rt, $db, 2)], $this->relay($dialer, $acceptor),
                'The outgoing endpoint transfers its waiting frames and repairs only after receiving the ack');
        } else {
            $this->relay($dialer, $acceptor);
        }
        return [$first, $second];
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
     * @return list<PeerDTO> Complete decoded frames, with the same bytes delivered to the actual parser
     */
    private function relay(array $from, array $to): array
    {
        $from[0]->write();
        $bytes = socket_read($from[1], 65536);
        if ($bytes === false) {
            return [];
        }
        self::assertSame(strlen($bytes), socket_write($to[1], $bytes));
        $to[0]->read();
        return $this->decode($bytes);
    }

    /**
     * @param array{PeerLink, Socket} $from Sending endpoint
     * @return list<PeerDTO> Entire decoded output, without a consumer applying the snapshot
     */
    private function take(array $from): array
    {
        $from[0]->write();
        $bytes = socket_read($from[1], 65536);
        return $bytes === false ? [] : $this->decode($bytes);
    }

    /**
     * Relays what the peer's old endpoint still wrote, its drain marker last, which lets this node's
     * replacement parse the frames that waited behind its old endpoint's inbound.
     *
     * @param array{PeerLink, Socket} $oldPeer The peer's old endpoint
     * @param array{PeerLink, Socket} $old This node's old endpoint
     * @param array{PeerLink, Socket} $new This node's replacement endpoint
     */
    private function readOldDrain(array $oldPeer, array $old, array $new): void
    {
        $read = $this->relay($oldPeer, $old);
        self::assertInstanceOf(PeerDrainDTO::class, $read[array_key_last($read)] ?? null, 'The old endpoint ends with the drain marker');
        $new[0]->read();
    }

    /**
     * @param string $bytes Complete newline-delimited protocol bytes
     * @return list<PeerDTO> Every frame, in exact order
     */
    private function decode(string $bytes): array
    {
        return array_map(PeerDTO::fromWire(...), explode("\n", rtrim($bytes, "\n")));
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

    /** @param ReaderRepairManager $manager Actual source FIFO owner */
    private function drainManager(ReaderRepairManager $manager): void
    {
        for ($portion = 0; $portion < 4096 && $this->phase($manager, 'hasRunnableSignalDispatch'); ++$portion) {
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
