<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\RtClaimSink;
use Hilos\Cluster\RtSyncSink;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Source\SourceChange;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use SplQueue;

/** Each end of a new node session re-reads its database copies once. */
final class PeerSessionDbReReadTest extends TestCase
{
    private ScriptedPeerNetwork $network;

    /** @var array<string, list<string>> Hand-overs and database re-reads observed at each node, in order */
    private array $events = [];

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->recordReReads('a');
        $this->recordReReads('b');
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testBothNodesReReadWhenTheirSessionStarts(): void
    {
        foreach (['a', 'b'] as $node) {
            $this->onHandOver($node, function (string $peer) use ($node): void {
                $this->events[$node][] = "handover:$peer";
            });
        }
        $this->connect();

        self::assertSame(['handover:b', 'reread:b'], $this->events['a']);
        self::assertSame(['handover:a', 'reread:a'], $this->events['b']);
    }

    public function testResumeReReadsOnceAfterTheFirstHandOverFailed(): void
    {
        $held = null;
        $this->onHandOver('a', function (string $peer) use (&$held): void {
            if ($held === null) {
                $held = $this->session('a', $peer);
                throw new RuntimeException('Connection hand-over interrupted');
            }
        });
        // Node b completes its hand-overs before a reads the welcome and loses its writer.
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->link());
        self::assertSame([], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);

        $pipe = $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->link());
        self::assertSame(['reread:b'], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);

        $pipe->cut();
        $this->network->run();
        $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b'], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);
    }

    public function testResumeReReadsOnceWhenTheFirstHandOverClosesItsWriter(): void
    {
        $held = null;
        $this->onHandOver('a', function (string $peer) use (&$held): void {
            if ($held === null) {
                $held = $this->session('a', $peer);
                $this->network->server('a')->cutPeerLink($peer);
            }
        });
        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->link());
        self::assertSame([], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);

        $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->writer());
        self::assertSame(['reread:b'], $this->events['a']);
        self::assertSame(['reread:a'], $this->events['b']);
    }

    public function testASessionThatEndsDuringItsFirstHandOverNeverReReads(): void
    {
        $held = null;
        $this->onHandOver('a', function (string $peer) use (&$held): void {
            if ($held === null) {
                $held = $this->session('a', $peer);
                $held->session->end(PeerSessionEndReason::ResendBufferFull);
            }
        });
        $this->connect();
        self::assertSame(PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
        self::assertSame([], $this->events['a']);

        $this->connect();
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b'], $this->events['a']);
    }

    #[TestWith(['keep'])]
    #[TestWith(['resume'])]
    #[TestWith(['end'])]
    public function testTheInitialPictureHasToTakeItsPlaceBeforeDatabaseReRead(string $writer): void
    {
        $a = $this->network->server('a');
        $queue = new SplQueue();
        $a->setSourceInterestDelivery(static function (Closure $delivery) use ($queue): void {
            $queue->enqueue($delivery(SignalDispatcherFixture::direct()));
        });
        PeerSourceInterestFrames::publish($a, [], ['records']);
        $this->onHandOver('a', function (string $peer): void {
            $this->events['a'][] = "handover:$peer";
        });
        $positions = [];
        $db = $this->createStub(DbSyncSink::class);
        $db->method('reReadOnNewSession')->willReturnCallback(function (string $peer) use (&$positions): void {
            $this->events['a'][] = "reread:$peer";
            $positions[] = $this->session('a', $peer)->session->nextPosition();
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerDbSyncSink($db));

        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $picturePosition = $held->session->nextPosition();
        self::assertSame(['handover:b'], $this->events['a']);
        self::assertTrue($held->owesDbReRead());
        if ($writer !== 'keep') {
            $pipe->cut();
            $this->network->run();
            if ($writer === 'end') {
                $this->network->outlast('a', 'b');
            }
        }

        $this->network->within('a', static function () use ($queue): void {
            while (!$queue->isEmpty()) {
                foreach ($queue->dequeue() as $_) {
                }
            }
        });
        $this->network->run();
        if ($writer === 'end') {
            self::assertSame([], $positions);
            return;
        }
        if ($writer === 'resume') {
            self::assertSame([], $positions);
            $pipe = $this->connect();
            self::assertSame($held, $this->session('a', 'b'));
        }

        self::assertSame([$picturePosition + 1], $positions);
        self::assertFalse($held->owesDbReRead());
        $pictures = array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::SourceInterest);
        self::assertEquals([PeerSourceInterestFrames::snapshot([], ['records'], 2)], array_values($pictures));
    }

    /** A placement callback can end the session in the same turn that puts the peer online. */
    public function testSessionEndDuringPlacementSkipsTheJoinAndRemainingHandOvers(): void
    {
        $held = null;
        $this->recordJoinsAndLeaves('a');
        $this->onHandOver('a', function (string $peer): void {
            $this->events['a'][] = "handover:$peer";
        });
        $this->onPlacementHandOver('a', function () use (&$held): void {
            self::assertTrue(Hilos::$cluster->registry()->isOnline('b'));
            $held = $this->session('a', 'b');
            $held->session->end(PeerSessionEndReason::ResendBufferFull);
        });

        $this->connect();

        self::assertSame(PeerSessionEndReason::ResendBufferFull, $held->session->endReason());
        self::assertFalse($this->network->within('a', static fn (): bool => Hilos::$cluster->registry()->isOnline('b')));
        self::assertSame(['left:b'], $this->events['a']);
    }

    /** A writer cut in the same turn preserves the peer's join and the session's database re-read. */
    public function testWriterCutDuringPlacementKeepsTheJoinAndReReadsOnResume(): void
    {
        $held = null;
        $this->recordJoinsAndLeaves('a');
        $this->onHandOver('a', function (string $peer): void {
            $this->events['a'][] = "handover:$peer";
        });
        $this->onPlacementHandOver('a', function () use (&$held): void {
            $held = $this->session('a', 'b');
            $this->network->server('a')->cutPeerLink('b');
        });

        $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->link());
        self::assertTrue($this->network->within('a', static fn (): bool => Hilos::$cluster->registry()->isOnline('b')));
        self::assertSame(['joined:b'], $this->events['a']);

        $pipe = $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->writer());
        self::assertSame(['joined:b', 'handover:b', 'reread:b'], $this->events['a']);

        $pipe->cut();
        $this->network->run();
        $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(['joined:b', 'handover:b', 'reread:b', 'handover:b'], $this->events['a']);
    }

    /** Quorum recovery can cut the writer after registration and before placement. */
    public function testWriterCutOnQuorumGainKeepsTheHostedSnapshotAndJoin(): void
    {
        $held = null;
        $this->recordJoinsAndLeaves('a');
        $this->recordHandOvers('a');
        $this->onPlacementHandOver('a', function (): void {
            $this->events['a'][] = 'placement:b';
        });
        $server = $this->network->server('a');
        $observer = $this->createStub(LeadershipObserver::class);
        $observer->method('onQuorumGained')->willReturnCallback(function () use ($server, &$held): void {
            $this->events['a'][] = 'quorum';
            if ($held === null) {
                $held = $this->session('a', 'b');
                self::assertSame($held->id, $server->cutPeerLink('b'));
            }
        });
        $this->installQuorumObserver($observer);

        $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->writer());
        self::assertTrue($this->network->within('a', static fn (): bool => Hilos::$cluster->registry()->isOnline('b')));
        self::assertSame(['quorum', 'placement:b', 'joined:b'], $this->events['a']);

        $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->writer());
        self::assertSame(
            [
                'quorum', 'placement:b', 'joined:b', 'quorum', 'noteNodeReachable:b',
                'askRtSnapshotsFromNode:b', 'handover:b', 'reread:b',
            ],
            $this->events['a'],
        );
        $hosted = 'p2 a>b ' . PeerTopicSnapshotDTO::MESSAGE_TYPE;
        self::assertContains($hosted, $this->network->journal());
    }

    /**
     * The replacing writer makes the peer online on its first full handshake.
     *
     * @param bool $cutOnQuorumGain Whether to cut before placement instead of inside its callback
     */
    #[TestWith([true], 'cut on quorum gain')]
    #[TestWith([false], 'cut during placement')]
    public function testLiveReplacementCutKeepsThePlacementAndJoinForTheSameSession(bool $cutOnQuorumGain): void
    {
        $server = $this->network->server('a');
        $this->recordHandOvers('a');
        $membership = $this->createStub(MembershipObserver::class);
        $membership->method('onNodeJoined')->willReturnCallback(function (ClusterNode $peer) use ($server): void {
            $this->events['a'][] = "joined:{$peer->nodeId}";
            self::assertTrue($server->sendToNode($peer->nodeId, new PeerTopicResyncDTO(PeerTopicName::PlacementView)));
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerMembershipObserver($membership));

        $clusterEnabled = EnvConstants::CLUSTER_ENABLED->name;
        putenv("$clusterEnabled=false");
        try {
            $first = $this->network->link('a', 'b');
            $this->network->run();
        } finally {
            putenv("$clusterEnabled=true");
        }
        $held = $this->session('a', 'b');
        $original = $held->writer();
        self::assertNotNull($original);
        self::assertTrue($held->owesDbReRead());
        self::assertFalse($this->network->within('a', static fn (): bool => Hilos::$cluster->registry()->isOnline('b')));
        self::assertSame([], $this->events['a']);

        $cut = static function () use ($held, $original, $server): void {
            self::assertNotNull($held->writer());
            self::assertNotSame($original, $held->writer());
            self::assertSame($held->id, $server->cutPeerLink('b'));
        };
        $quorum = $this->createStub(LeadershipObserver::class);
        $gains = 0;
        $quorum->method('onQuorumGained')->willReturnCallback(function () use ($cutOnQuorumGain, $cut, &$gains): void {
            $this->events['a'][] = 'quorum';
            if (++$gains === 1 && $cutOnQuorumGain) {
                $cut();
            }
        });
        $this->installQuorumObserver($quorum);
        $this->onPlacementHandOver('a', function () use ($cutOnQuorumGain, $cut): void {
            $this->events['a'][] = 'placement:b';
            if (!$cutOnQuorumGain) {
                $cut();
            }
        });

        $placementPosition = $held->session->nextPosition();
        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        self::assertTrue($first->isCut());
        self::assertTrue($replacement->isCut());
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->writer());
        self::assertTrue($this->network->within('a', static fn (): bool => Hilos::$cluster->registry()->isOnline('b')));
        self::assertTrue($held->owesDbReRead());
        self::assertSame(['quorum', 'placement:b', 'joined:b'], $this->events['a']);
        self::assertSame($placementPosition + 2, $held->session->nextPosition());

        $resumed = $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->writer());
        self::assertFalse($held->owesDbReRead());
        self::assertSame(
            [
                'quorum', 'placement:b', 'joined:b', 'quorum', 'noteNodeReachable:b',
                'askRtSnapshotsFromNode:b', 'handover:b', 'reread:b',
            ],
            $this->events['a'],
        );
        $placements = [];
        foreach ($resumed->deliveredFrames('a') as $wire) {
            $frame = PeerDTO::fromWire($wire);
            if ($frame instanceof PeerTopicResyncDTO || ($frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::HostedAgents)) {
                $placements[json_decode($wire, true)[PeerSessionWire::FIELD_SEQUENCE]] = $frame::MESSAGE_TYPE;
            }
        }
        self::assertSame([
            $placementPosition => PeerTopicSnapshotDTO::MESSAGE_TYPE,
            $placementPosition + 1 => PeerTopicResyncDTO::MESSAGE_TYPE,
        ], $placements);
    }

    public function testAnnouncedLeaveReturnRestoresSessionDutiesWhenItsWriterCutsOnQuorumGain(): void
    {
        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $records = [];
        $membership = $this->createStub(MembershipObserver::class);
        $membership->method('onNodeJoined')->willReturnCallback(function (ClusterNode $node): void {
            $this->events['a'][] = "joined:{$node->nodeId}";
        });
        $membership->method('onNodeLeft')->willReturnCallback(function (ClusterNode $node): void {
            $this->events['a'][] = "left:{$node->nodeId}";
        });
        $membership->method('onNodeRecordChanged')->willReturnCallback(static function (ClusterNode $node) use (&$records): void {
            $records[] = [$node->online, $node->start];
        });
        $remote = new ClusterClientLocation('a');
        $local = new ClusterClientLocation('b');
        $claims = [];
        $sink = $this->createStub(RtClaimSink::class);
        $sink->method('applyRemoteRtClaims')->willReturnCallback(
            static function (string $nodeId, array $claimed, ?SignalDispatch $origin, Closure $current) use (&$claims): void {
                if ($current()) {
                    $claims[] = ['apply', $nodeId, array_map(static fn (PeerRtClaimEntry $claim): array => $claim->collectionKeys, $claimed)];
                }
            },
        );
        $sink->method('forgetRemoteRtClaims')->willReturnCallback(static function (string $nodeId) use (&$claims): void {
            $claims[] = ['forget', $nodeId];
        });
        $this->network->within('a', static function () use ($remote, $sink, $membership): void {
            Hilos::$cluster->registerClientConnections($remote);
            Hilos::$cluster->registerRtClaimSink($sink);
            Hilos::$cluster->registerMembershipObserver($membership);
        });
        $this->network->within('b', static function () use ($local, $b): void {
            Hilos::$cluster->registerClientConnections($local);
            $added = $local->diffLocal(['tab']);
            $b->broadcastConnectionsDelta($added['opened'], $added['closed']);
            $b->announceRtClaims([new PeerRtClaimEntry('owner', 'owner', null, ['rows'])]);
        });
        $cut = false;
        $quorum = $this->createStub(LeadershipObserver::class);
        $quorum->method('onQuorumGained')->willReturnCallback(static function () use ($a, &$cut): void {
            if ($cut) {
                $cut = false;
                self::assertNotNull($a->cutPeerLink('b'));
            }
        });
        $this->installQuorumObserver($quorum);
        $this->connect();
        $held = $this->session('a', 'b');
        self::assertFalse($held->owesDbReRead());

        $this->network->within('b', static fn () => PeerSourceInterestFrames::publish($b, ['rows'], ['records']));
        $this->network->run();
        $readers = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($a);
        self::assertTrue($readers->holds('b', SourceChange::KIND_RT, 'rows'));
        self::assertTrue($readers->holds('b', SourceChange::KIND_DB, 'records'));
        self::assertSame('b', $remote->nodeFor('tab'));
        self::assertSame([['apply', 'b', [['rows']]]], $claims);

        $topic = new ReflectionProperty(PeerServer::class, 'membershipTopic')->getValue($b);
        self::assertInstanceOf(MembershipTopic::class, $topic);
        $this->network->within('b', static fn () => $topic->publishLeaving(null));
        $this->network->run();
        self::assertSame(['joined:b', 'reread:b', 'left:b'], $this->events['a']);
        self::assertFalse($readers->holds('b', SourceChange::KIND_RT, 'rows'));
        self::assertFalse($readers->holds('b', SourceChange::KIND_DB, 'records'));
        self::assertNull($remote->nodeFor('tab'));
        self::assertSame([['apply', 'b', [['rows']]], ['forget', 'b']], $claims);
        $records = [];

        $cut = true;
        $this->connect();
        self::assertFalse($cut, 'The returning writer is cut inside quorum gain');
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNull($held->writer());
        self::assertNull($held->session->endReason());
        self::assertTrue($this->network->within('a', static fn (): bool => Hilos::$cluster->registry()->isOnline('b')));

        $this->connect();
        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->writer());
        self::assertSame(
            [[[true, $held->remoteStart]], ['joined:b', 'reread:b', 'left:b', 'joined:b'],
                true, true, 'b', [['apply', 'b', [['rows']]], ['forget', 'b'], ['apply', 'b', [['rows']]]]],
            [$records, $this->events['a'], $readers->holds('b', SourceChange::KIND_RT, 'rows'),
                $readers->holds('b', SourceChange::KIND_DB, 'records'), $remote->nodeFor('tab'), $claims],
        );
    }

    /** An unavailable registry leaves the initial hand-over and its re-read for a resumed writer. */
    public function testUnavailableRegistryDefersReReadUntilTheSameSessionCompletesHandOver(): void
    {
        $this->recordHandOvers('a');
        $this->onPlacementHandOver('a', function (): void {
            $this->events['a'][] = 'placement:b';
        });
        $clusterEnabled = EnvConstants::CLUSTER_ENABLED->name;
        putenv("$clusterEnabled=false");
        try {
            $pipe = $this->connect();
        } finally {
            putenv("$clusterEnabled=true");
        }

        $held = $this->session('a', 'b');
        self::assertNotNull($held->writer());
        self::assertSame([], $this->events['a']);
        $pipe->cut();
        $this->network->run();
        $this->connect();

        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->writer());
        self::assertSame(
            ['placement:b', 'noteNodeReachable:b', 'askRtSnapshotsFromNode:b', 'handover:b', 'reread:b'],
            $this->events['a'],
        );
    }

    /** A live replacement repairs what it can while the first full hand-over waits for the registry. */
    public function testLiveReplacementDefersReReadUntilTheRegistryReturns(): void
    {
        $this->recordHandOvers('a');
        $this->network->within('a', static fn () => Hilos::$cluster->registerClientConnections(new ClusterClientLocation('a')));
        $this->onPlacementHandOver('a', function (): void {
            $this->events['a'][] = 'placement:b';
        });
        $clusterEnabled = EnvConstants::CLUSTER_ENABLED->name;
        putenv("$clusterEnabled=false");
        try {
            $first = $this->connect();
            $held = $this->session('a', 'b');
            self::assertNotNull($held->writer());
            $second = $this->connect();
            self::assertTrue($first->isCut());
            self::assertFalse($second->isCut());
            self::assertSame($held, $this->session('a', 'b'));
            self::assertNotNull($held->writer());
            self::assertTrue($held->owesDbReRead());
        } finally {
            putenv("$clusterEnabled=true");
        }
        self::assertSame(['handover:b'], $this->events['a']);
        $firstFrames = array_map(PeerDTO::fromWire(...), $first->deliveredFrames('a'));
        self::assertContainsEquals(
            new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([])),
            $firstFrames,
        );
        $frames = array_values(array_filter(array_map(PeerDTO::fromWire(...), $second->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::SourceInterest));
        self::assertEquals(
            [],
            $frames,
        );

        $third = $this->connect();
        self::assertTrue($second->isCut());
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(
            [
                'handover:b', 'placement:b', 'noteNodeReachable:b',
                'askRtSnapshotsFromNode:b', 'handover:b', 'reread:b',
            ],
            $this->events['a'],
        );

        $this->connect();
        self::assertTrue($third->isCut());
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(
            [
                'handover:b', 'placement:b', 'noteNodeReachable:b',
                'askRtSnapshotsFromNode:b', 'handover:b', 'reread:b', 'handover:b',
            ],
            $this->events['a'],
        );
    }

    /** The first full hand-over repairs reader interest and retains the claims topic before the DB re-read. */
    public function testFirstFullHandOverOnAReplacementRetainsClaimsAndRepairsDeferredInterest(): void
    {
        $a = $this->network->server('a');
        $b = $this->network->server('b');
        $this->network->within('a', static fn () => Hilos::$cluster->registerClientConnections(new ClusterClientLocation('a')));
        $claimQueue = new SplQueue();
        $appliedClaims = [];
        $claimsA = $this->createStub(RtClaimSink::class);
        $claimsA->method('applyRemoteRtClaims')->willReturnCallback(
            static function (string $nodeId, array $claims, ?SignalDispatch $origin, Closure $sourceCurrent) use (
                $claimQueue, &$appliedClaims,
            ): void {
                $claimQueue->enqueue(static function () use ($nodeId, $sourceCurrent, &$appliedClaims): void {
                    if ($sourceCurrent()) {
                        $appliedClaims[] = $nodeId;
                    }
                });
            },
        );
        $this->network->within('a', static function () use ($a, $claimsA): void {
            $a->announceRtClaims([]);
            Hilos::$cluster->registerRtClaimSink($claimsA);
        });

        $clusterEnabled = EnvConstants::CLUSTER_ENABLED->name;
        putenv("$clusterEnabled=false");
        try {
            $first = $this->connect();
        } finally {
            putenv("$clusterEnabled=true");
        }
        $held = $this->session('a', 'b');
        self::assertTrue($held->owesDbReRead());
        $this->network->within('a', static fn () => PeerSourceInterestFrames::publish($a, ['rows'], ['records']));
        $this->network->run();
        $readers = new ReflectionProperty(PeerServer::class, 'nodeReaderMap')->getValue($b);
        self::assertTrue($readers->holds('a', SourceChange::KIND_RT, 'rows'));
        self::assertTrue($readers->holds('a', SourceChange::KIND_DB, 'records'));

        $interestQueue = new SplQueue();
        $b->setSourceInterestDelivery(static function (Closure $delivery) use ($interestQueue): void {
            $interestQueue->enqueue($delivery(SignalDispatcherFixture::direct()));
        });
        $interestPosition = $held->session->nextPosition();
        $claimPosition = $this->session('b', 'a')->session->nextPosition();
        $this->network->within('a', static fn () => PeerSourceInterestFrames::publish($a, [], []));
        $this->network->within('b', static fn () => $b->announceRtClaims([]));
        $this->network->run();
        self::assertTrue($held->session->hasReceipt($interestPosition));
        self::assertTrue($this->session('b', 'a')->session->hasReceipt($claimPosition));
        self::assertCount(1, $interestQueue);
        self::assertCount(1, $claimQueue);
        $oldInterest = new SignalDispatch(null, static fn (): Generator => $interestQueue->dequeue());
        $oldInterest->runPortion(1);
        $oldClaim = $claimQueue->dequeue();

        $rt = $this->createStub(RtSyncSink::class);
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($rt));
        $reReadPositions = [];
        $db = $this->createStub(DbSyncSink::class);
        $db->method('reReadOnNewSession')->willReturnCallback(static function () use ($held, &$reReadPositions): void {
            $reReadPositions[] = $held->session->nextPosition();
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerDbSyncSink($db));
        $replacement = $this->connect();
        self::assertTrue($first->isCut());
        self::assertSame($held, $this->session('a', 'b'));

        $this->network->within('b', static fn () => $oldInterest->runPortion(256));
        self::assertFalse($oldInterest->hasWork());
        $this->network->within('a', $oldClaim);
        self::assertSame(['b'], $appliedClaims, 'The accepted picture belongs to the resumed session');
        self::assertFalse($readers->holds('a', SourceChange::KIND_RT, 'rows'));
        self::assertFalse($readers->holds('a', SourceChange::KIND_DB, 'records'));

        self::assertCount(1, $reReadPositions);
        $pictures = [];
        foreach ($first->deliveredFrames('a') as $wire) {
            $frame = PeerFreezeWireFixture::frame($wire);
            if ($frame instanceof PeerTopicSnapshotDTO && $frame->topic !== PeerTopicName::Membership) {
                self::assertLessThan($reReadPositions[0], json_decode($wire, true)[PeerSessionWire::FIELD_SEQUENCE]);
                $pictures[] = $frame;
            }
        }
        self::assertEquals([
            new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture(null, null)),
            new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([])),
            new PeerTopicSnapshotDTO(PeerTopicName::RtClaims, 1, new RtClaimsPicture([])),
            PeerSourceInterestFrames::snapshot([], []),
        ], $pictures);
        $transfers = [];
        foreach ($replacement->deliveredFrames('a') as $wire) {
            $frame = PeerFreezeWireFixture::frame($wire);
            if ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO) {
                $position = json_decode($wire, true)[PeerSessionWire::FIELD_SEQUENCE];
                self::assertLessThan($reReadPositions[0], $position);
                $transfers[] = $frame;
            }
        }
        self::assertEquals([], $transfers);
        self::assertSame([
            PeerWelcomeDTO::class, PeerResumeDecisionDTO::class, PeerProtectedModeNodeReportDTO::class,
        ], array_values(array_filter(
            array_map(static fn (string $wire): string => PeerDTO::fromWire($wire)::class, $replacement->deliveredFrames('a')),
            static fn (string $type): bool => !in_array($type, [PeerSessionAckDTO::class, PeerPingDTO::class, PeerPongDTO::class], true),
        )));
        self::assertCount(0, $interestQueue, 'The replacement keeps the accepted withdrawal without a repeat');
        self::assertFalse($readers->holds('a', SourceChange::KIND_RT, 'rows'));
        self::assertFalse($readers->holds('a', SourceChange::KIND_DB, 'records'));
        self::assertCount(0, $claimQueue, 'A replacement does not ask for a new claims picture');
    }

    public function testOnlineRowFromAnEndedSessionDoesNotSkipTheNextSessionsHandOver(): void
    {
        $first = $this->connect();
        $ended = $this->session('a', 'b');
        $registry = $this->network->within('a', static fn () => Hilos::$cluster->registry());
        self::assertTrue($registry->isOnline('b'));
        self::assertSame(['reread:b'], $this->events['a']);
        $this->recordHandOvers('a');
        $this->onPlacementHandOver('a', function (): void {
            $this->events['a'][] = 'placement:b';
        });

        $clusterEnabled = EnvConstants::CLUSTER_ENABLED->name;
        putenv("$clusterEnabled=false");
        try {
            $first->cut();
            $this->network->run();
            $this->network->outlast('a', 'b');
            self::assertSame(PeerSessionEndReason::Silence, $ended->session->endReason());
            $second = $this->connect();
            $held = $this->session('a', 'b');
            self::assertNotSame($ended, $held);
            self::assertNotNull($held->writer());
            self::assertSame(['reread:b'], $this->events['a']);
        } finally {
            putenv("$clusterEnabled=true");
        }

        self::assertTrue($registry->isOnline('b'));
        $this->connect();
        self::assertTrue($second->isCut());
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(
            [
                'reread:b', 'placement:b', 'noteNodeReachable:b',
                'askRtSnapshotsFromNode:b', 'handover:b', 'reread:b',
            ],
            $this->events['a'],
        );
        self::assertContains('p3 a>b ' . PeerTopicSnapshotDTO::MESSAGE_TYPE, $this->network->journal());
    }

    public function testReconnectingWithinTheSessionWindowKeepsTheCopies(): void
    {
        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        self::assertNull($held->link());

        $this->connect();

        self::assertSame($held, $this->session('a', 'b'));
        self::assertNotNull($held->link());
        self::assertSame(['reread:b'], $this->events['a']);
    }

    public function testReplacingTheWorkingLinkKeepsTheCopies(): void
    {
        $previous = $this->connect();
        $held = $this->session('a', 'b');

        $replacement = $this->connect();

        self::assertTrue($previous->isCut());
        self::assertFalse($replacement->isCut());
        self::assertSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b'], $this->events['a']);
    }

    public function testReReadAfterSilenceWaitsForTheNextSession(): void
    {
        $asked = [];
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('askRtSnapshotsFromNode')->willReturnCallback(static function (PeerNodeSession $session) use (&$asked): void {
            $asked[] = $session;
        });
        $this->network->within('a', static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();

        $this->disconnectCheck($held)($held->disconnectDeadline);
        self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
        self::assertSame(['reread:b'], $this->events['a']);

        $nextPipe = $this->connect();
        $next = $this->session('a', 'b');
        self::assertNotSame($held, $next);
        self::assertSame($held->remoteStart, $next->remoteStart);
        self::assertSame([$held, $next], $asked);
        foreach ([$pipe, $nextPipe] as $connection) {
            $frames = array_map(PeerDTO::fromWire(...), $connection->deliveredFrames('a'));
            self::assertCount(1, array_filter($frames, static fn (PeerDTO $frame): bool =>
                $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::SourceInterest));
        }
        self::assertSame(['reread:b', 'reread:b'], $this->events['a']);
    }

    public function testPeerRestartInsideTheWindowTriggersOneMoreReRead(): void
    {
        $pipe = $this->connect();
        $held = $this->session('a', 'b');
        $pipe->cut();
        $this->network->run();
        self::assertNull($held->session->endReason());
        self::assertSame(['reread:b'], $this->events['a']);

        $this->network->restart('b');
        $this->connect();

        self::assertSame(PeerSessionEndReason::NewStart, $held->session->endReason());
        self::assertNotSame($held, $this->session('a', 'b'));
        self::assertSame(['reread:b', 'reread:b'], $this->events['a']);
    }

    /** @param string $node Node whose DB sink records each re-read */
    private function recordReReads(string $node): void
    {
        $this->events[$node] = [];
        $sink = $this->createStub(DbSyncSink::class);
        $sink->method('reReadOnNewSession')->willReturnCallback(function (string $peer) use ($node): void {
            $this->events[$node][] = "reread:$peer";
        });
        $this->network->within($node, static fn () => Hilos::$cluster->registerDbSyncSink($sink));
    }

    /** @param string $node Node whose membership observer shares the hand-over and re-read event log */
    private function recordJoinsAndLeaves(string $node): void
    {
        $observer = $this->createStub(MembershipObserver::class);
        $observer->method('onNodeJoined')->willReturnCallback(function (ClusterNode $peer) use ($node): void {
            $this->events[$node][] = "joined:{$peer->nodeId}";
        });
        $observer->method('onNodeLeft')->willReturnCallback(function (ClusterNode $peer) use ($node): void {
            $this->events[$node][] = "left:{$peer->nodeId}";
        });
        $this->network->within($node, static fn () => Hilos::$cluster->registerMembershipObserver($observer));
    }

    /** @param LeadershipObserver $observer Observer of node a's quorum */
    private function installQuorumObserver(LeadershipObserver $observer): void
    {
        $server = $this->network->server('a');
        $this->network->within('a', static function () use ($server, $observer): void {
            $coordinator = PeerTestVoting::coordinator(new ClusterConsensusConfig('a', ['a', 'b', 'c'], 2, 1500, 3000, 500), $server, $observer);
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);
        });
    }

    /**
     * @param string $node Node preparing its first hosted snapshot
     * @param Closure(): void $handOver Runs once while a snapshot is selected for the exact session
     */
    private function onPlacementHandOver(string $node, Closure $handOver): void
    {
        $server = $this->network->server($node);
        $server->registerPlacementTopic(
            PeerTopicName::HostedAgents,
            new HostedAgentsPicture([], null),
            static function (): void {},
            beforeFirstSnapshot: $handOver,
        );
    }

    /**
     * @param string $node Node recovering its page handoffs
     * @param Closure(string): void $handOver Receives the peer at the page recovery cue
     */
    private function onHandOver(string $node, Closure $handOver): void
    {
        $sink = $this->createStub(ClientSignalSink::class);
        $sink->method('recoverPeerPageHandoffs')->willReturnCallback($handOver);
        $this->network->within($node, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
    }

    /** @param string $node Node whose RT and connection hand-overs share the re-read event log */
    private function recordHandOvers(string $node): void
    {
        $sink = $this->createStub(RtSyncSink::class);
        $sink->method('noteNodeReachable')->willReturnCallback(function (string $peer) use ($node): void {
            $this->events[$node][] = "noteNodeReachable:$peer";
        });
        $sink->method('askRtSnapshotsFromNode')->willReturnCallback(function (PeerNodeSession $session) use ($node): void {
            $this->events[$node][] = "askRtSnapshotsFromNode:{$session->nodeId}";
        });
        $this->network->within($node, static fn () => Hilos::$cluster->registerRtSyncSink($sink));
        $this->onHandOver($node, function (string $peer) use ($node): void {
            $this->events[$node][] = "handover:$peer";
        });
    }

    /** @return ScriptedPeerPipe Link dialed by node 'b' after both sides have processed the handshake */
    private function connect(): ScriptedPeerPipe
    {
        $pipe = $this->network->link('b', 'a');
        $this->network->run();
        return $pipe;
    }

    /**
     * @param string $node Node holding the session
     * @param string $peer Node the session is with
     * @return PeerNodeSession Session the node holds with its peer
     */
    private function session(string $node, string $peer): PeerNodeSession
    {
        return Closure::bind(fn (): PeerNodeSession => $this->sessions[$peer], $this->network->server($node), PeerServer::class)();
    }

    /**
     * @param PeerNodeSession $held Session whose current cut to capture
     * @return Closure(float): void Same deadline check used by the native timer, at the supplied monotonic instant
     */
    private function disconnectCheck(PeerNodeSession $held): Closure
    {
        $generation = $held->disconnectGeneration;
        $check = Closure::bind(fn (float $now) => $this->expireSession($held, $generation, $now), $this->network->server('a'), PeerServer::class);
        return fn (float $now) => $this->network->within('a', fn () => $check($now));
    }
}
