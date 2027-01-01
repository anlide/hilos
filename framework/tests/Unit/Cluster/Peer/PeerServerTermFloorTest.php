<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Peer\Topic\PlacementViewChange;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\RtClaimRefusalsPicture;
use Hilos\Cluster\Peer\DTO\PeerWelcomeDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Fs\Exception\FileWriteException;
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

/** Observe the term floor between the slave's handshake and the next election tick. */
final class PeerServerTermFloorTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;

    /** @param bool $refuseSave Whether the real save path refuses its next filesystem operation */
    #[TestWith([false], 'permitted continuation reaches the writer')]
    #[TestWith([true], 'filesystem refusal closes only consensus delivery')]
    public function testConsensusFanoutAndHeartbeatContinuationStopOnPublicationFailure(bool $refuseSave): void
    {
        $this->network->addNode('b');
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $server = $this->network->server('b');
        $heartbeat = new PeerHeartbeatDTO(2, 'b', true);
        $ping = new PeerPingDTO('ordinary-delivery');
        $this->network->within('b', function () use ($server, $heartbeat, $ping, $refuseSave): void {
            $failures = [];
            $coordinator = PeerTestVoting::coordinator(
                new ClusterConsensusConfig('b', ['a', 'b'], 2, 1000, 1000, 100),
                $server,
                $this->createStub(LeadershipObserver::class),
                static function (FileWriteException $failure) use (&$failures): void {
                    $failures[] = $failure;
                },
                savedTerm: 1,
            );
            new ReflectionProperty(PeerServer::class, 'coordinator')->setValue($server, $coordinator);
            $coordinator->tick(0.0);
            $coordinator->tick(1.0);
            $sessions = new ReflectionProperty(PeerServer::class, 'sessions')->getValue($server);
            foreach ([VoteStage::Poll, VoteStage::Election] as $stage) {
                $server->onVoteReply(PeerTestVoting::reply($coordinator, 2, 'a', $stage), $sessions['a']->writer());
            }
            self::assertTrue($coordinator->amLeader());
            self::assertSame($heartbeat->term, $coordinator->term());
            $pending = $server->captureBroadcastDelivery(static function () use ($server, $heartbeat, $ping): void {
                $server->broadcastToMasters($heartbeat);
                $server->broadcastToNodes($ping);
            });

            $record = $coordinator->voterRecord();
            if ($refuseSave) {
                $coordinator->reconcileVoterSet([], 3, $server->publishLocalVoting(...), static fn (): false => false);
                self::assertCount(1, $failures);
                $server->onHeartbeat(new PeerHeartbeatDTO(3, 'a', true), $sessions['a']->writer());
                self::assertFalse($coordinator->amLeader());
                self::assertFalse($coordinator->hasQuorum());
                self::assertNull($coordinator->leaderId());
                self::assertFalse($coordinator->leaderWebSocketOpen());
            }
            self::assertSame($refuseSave, $coordinator->voterSetFailed());
            self::assertSame($heartbeat->term, $coordinator->term(), 'No higher term was applied');
            self::assertSame($record, $coordinator->voterRecord());
            foreach ($pending as $_) {
            }
        });
        $this->network->run();
        $delivered = $pipe->deliveredFrames('b');
        self::assertContains($ping->toJson(), $delivered);
        self::assertSame(!$refuseSave, in_array($heartbeat->toJson(), $delivered, true));
    }

    /**
     * @param bool $electBeforeJoin Whether a already leads when the slave connects
     * @param bool $slaveDials Whether the slave announces its term in hello
     */
    #[TestWith([false, true], 'slave joins before election')]
    #[TestWith([true, true], 'slave joins an elected leader')]
    #[TestWith([true, false], 'elected leader receives the term in welcome')]
    public function testSlaveTermFloorLetsTheNextLeaderAdoptTheExistingPlacement(bool $electBeforeJoin, bool $slaveDials): void
    {
        $oldOrder = new PlacementId('old', 5, 1);
        $slavePlacement = $this->installPlacement('s');
        $this->network->within('s', static function () use ($slavePlacement, $oldOrder): void {
            self::recognizeFormerLeader($slavePlacement, $oldOrder);
            PlaceRequestFixture::receive($slavePlacement, 'old', new PeerPlaceAgentDTO('render', '9', $oldOrder));
        });
        self::assertSame($oldOrder->toArray(), $slavePlacement->localPlacementId('render:9')?->toArray());

        $masterPlacement = $this->installPlacement('a');
        $now = 1000.0;
        $lostTerms = [];
        $coordinator = $this->installCoordinator($masterPlacement, $now, $lostTerms);
        if ($electBeforeJoin) {
            $this->tickElection($coordinator, $now);
        }
        self::assertSame($electBeforeJoin ? 1 : 0, $coordinator->term());
        self::assertSame($electBeforeJoin, $coordinator->amLeader());

        $pipe = $slaveDials ? $this->network->link('s', 'a') : $this->network->link('a', 's');
        $this->network->run();
        if (!$slaveDials) {
            $welcome = PeerDTO::fromWire($pipe->deliveredFrames('s')[0]);
            self::assertInstanceOf(PeerWelcomeDTO::class, $welcome);
            self::assertSame(5, $welcome->knownTerm);
            self::assertNull($welcome->voting);
        }
        self::assertSame(['s'], $this->network->server('a')->linkedNodeIds());
        self::assertSame(['a'], $this->network->server('s')->linkedNodeIds());
        $afterHandshake = [
            'term after handshake' => $coordinator->term(),
            'leader after handshake' => $coordinator->amLeader(),
            'terms lost at handshake' => $lostTerms,
        ];

        $this->tickElection($coordinator, $now);
        $this->network->run();
        $this->network->within('a', static fn () => $masterPlacement->tick($now));
        $this->network->run();

        $journal = $this->network->journal();
        $claims = [];
        $publications = [];
        foreach ($pipe->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange
                && $frame->change->value instanceof MembershipLeadershipClaim && $frame->change->value->leads) {
                $claims[] = $frame->change->value->term;
            }
            if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof PlacementViewChange
                && $frame->change->picture->view !== null) {
                $publications[] = $frame->change->picture->view->placementSnapshot->term;
            }
        }
        self::assertSame([6], array_slice($claims, -1));
        self::assertSame([6], $publications);
        $hosted = array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('s')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->picture instanceof HostedAgentsPicture);
        self::assertCount(1, $hosted);
        self::assertEquals($oldOrder, reset($hosted)->picture->agents[0]->placementId);
        $adopted = $masterPlacement->registry()->get('render:9');
        self::assertSame([
            'term after handshake' => $electBeforeJoin ? 5 : 0,
            'leader after handshake' => false,
            'terms lost at handshake' => $electBeforeJoin ? [1] : [],
            'elected term' => 6,
            'leader after election' => true,
            'adopted host' => 's',
            'adopted order' => $oldOrder->toArray(),
            'sent a place order' => false,
        ], [
            ...$afterHandshake,
            'elected term' => $coordinator->term(),
            'leader after election' => $coordinator->amLeader(),
            'adopted host' => $adopted?->nodeId,
            'adopted order' => $adopted?->placementId?->toArray(),
            'sent a place order' => in_array('p1 a>s ' . PeerPlaceAgentDTO::MESSAGE_TYPE, $journal, true),
        ], implode("\n", $journal));
    }

    public function testHigherWelcomeTermReleasesLeadershipBehindTheFullReplay(): void
    {
        $first = $this->network->link('a', 's', PeerSession::RESEND_LIMIT_BYTES * 2);
        $this->network->run();
        $sender = $this->session('a', 's');
        $prefix = $sender->session->writtenThrough();
        $ids = $this->cutWithFullResendWindow($first, 's');
        $last = $prefix + count($ids);
        self::assertSame($last, $sender->session->writtenThrough());
        self::assertSame($prefix, $sender->session->counters()->acknowledged);

        $slave = $this->installPlacement('s');
        $order = new PeerPlaceAgentDTO('render', '9', new PlacementId('old', 5, 1));
        $this->network->within('s', static function () use ($slave, $order): void {
            self::recognizeFormerLeader($slave, $order->placementId);
            PlaceRequestFixture::receive($slave, 'old', $order);
        });
        $now = 1000.0;
        $lostTerms = [];
        $coordinator = $this->installCoordinator($this->installPlacement('a'), $now, $lostTerms);
        $this->tickElection($coordinator, $now);
        self::assertTrue($coordinator->amLeader());
        // The election adds membership changes and its addressed refusal snapshot behind the full replay.
        self::assertSame($last + 5, $sender->session->counters()->sent);
        $loop = new EventLoop();
        $server = $this->network->server('a');
        $delivery = new ReflectionMethod(PeerServer::class, 'placementTopicSession');
        $topics = [];
        try {
            foreach ([PeerTopicName::HostedAgents, PeerTopicName::PlacementView] as $topic) {
                $topics[] = $held = $delivery->invoke($server, $sender, $topic);
                $held->bind($loop);
            }
            $second = $this->network->link('a', 's', self::WINDOW_PART_BYTES);
            $this->network->run();
            $this->network->within('a', $loop->tick(...));
            $this->network->run();
        } finally {
            foreach ($topics as $held) {
                $held->bind(null);
            }
            $loop->close();
        }

        self::assertSame([1], $lostTerms);
        self::assertSame(5, $coordinator->term());
        self::assertFalse($coordinator->amLeader());
        self::assertSame($sender, $this->session('a', 's'));
        self::assertFalse($second->isCut());
        $this->assertWindowAndBootstrap($second, $prefix, count($ids), [
            PeerTopicChangeDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE,
            PeerTopicSnapshotDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE, PeerTopicSnapshotDTO::MESSAGE_TYPE,
            PeerTopicSnapshotDTO::MESSAGE_TYPE,
        ]);
        self::assertContains((new PeerSessionAckDTO($last + 8))->toJson(), $second->deliveredFrames('s'));
        $membership = array_values(array_filter(array_map(PeerDTO::fromWire(...), $second->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange));
        self::assertCount(5, $membership);
        self::assertInstanceOf(MembershipVoting::class, $membership[0]->change->value);
        self::assertSame(MembershipVoting::STATE_ACTIVE, $membership[0]->change->value->state);
        self::assertNull($membership[0]->change->value->record);
        self::assertEquals(new MembershipLeadershipClaim(1, false), $membership[1]->change->value);
        self::assertInstanceOf(MembershipVoting::class, $membership[2]->change->value);
        self::assertSame(1, $membership[2]->change->value->record->term);
        self::assertEquals(new MembershipLeadershipClaim(1, true), $membership[3]->change->value);
        self::assertEquals(new MembershipLeadershipClaim(5, false), $membership[4]->change->value);
        $snapshots = array_values(array_filter(array_map(PeerDTO::fromWire(...), $second->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO && $frame->topic === PeerTopicName::RtClaimRefusals));
        self::assertEquals([new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([]))], $snapshots);
    }

    public function testReplacingAnOfflinePeersWriterRemembersTheTermUntilItsFirstVote(): void
    {
        $now = 1000.0;
        $lostTerms = [];
        $coordinator = $this->installCoordinator($this->installPlacement('a'), $now, $lostTerms);
        $reReads = $this->createMock(DbSyncSink::class);
        $reReads->expects(self::once())->method('reReadOnNewSession')->with('s');
        $this->network->within('a', static fn () => Hilos::$cluster->registerDbSyncSink($reReads));
        $first = $this->network->link('s', 'a');
        $this->network->run();
        $held = $this->session('a', 's');
        self::assertFalse($held->owesDbReRead());

        $slavePlacement = $this->installPlacement('s');
        $order = new PeerPlaceAgentDTO('render', '9', new PlacementId('old', 5, 1));
        $this->network->within('s', function () use ($slavePlacement, $order): void {
            self::recognizeFormerLeader($slavePlacement, $order->placementId);
            PlaceRequestFixture::receive($slavePlacement, 'old', $order);
            $this->network->server('s')->prepareShutdown();
        });
        $this->network->run();
        $registry = $this->network->within('a', static fn () => Hilos::$cluster->registry());
        self::assertFalse($registry->isOnline('s'));
        self::assertNotNull($held->writer());

        $this->network->link('s', 'a');
        $this->network->run();

        self::assertTrue($first->isCut());
        self::assertSame($held, $this->session('a', 's'));
        self::assertTrue($registry->isOnline('s'));
        self::assertSame(5, $held->writer()?->remoteKnownTerm());
        self::assertSame(5, $coordinator->voterSetTermFloor());
        self::assertSame(0, $coordinator->term());
        self::assertContains('p2 s>a ' . PeerTopicSnapshotDTO::MESSAGE_TYPE, $this->network->journal());
    }

    /** Give the slave enough advertised capacity for the order from its former leader. */
    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork(self::WINDOW_PART_BYTES);
        $this->network->addNode('a');
        $this->network->addNode('s', NodeRole::Slave, [ResourceProfile::RESOURCE_SLOTS . NodeCapacities::CAPACITY_SEPARATOR . '1']);
    }

    /** Drop both peer links and restore the process environment. */
    protected function tearDown(): void
    {
        $this->network->close();
    }

    /**
     * @param string $nodeId Owner of the real placement subsystem
     * @return ClusterPlacement Placement registered in the peer server and its node context
     */
    private function installPlacement(string $nodeId): ClusterPlacement
    {
        return $this->network->within($nodeId, function () use ($nodeId): ClusterPlacement {
            $server = $this->network->server($nodeId);
            $placement = new ClusterPlacement($nodeId, $server, new NativePlacementExecutor());
            Closure::bind(static function () use ($server, $placement): void {
                $server->placement = $placement;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);

            return $placement;
        });
    }

    /** @param PlacementId $order Order inherited from the former established leader */
    private static function recognizeFormerLeader(ClusterPlacement $host, PlacementId $order): void
    {
        $leadership = new MembershipLeadership();
        Hilos::$cluster->registerLeadership($leadership);
        $leadership->refresh([$order->leaderNodeId => new MembershipLeadershipClaim($order->term, true)]);
        $host->recognizeHostedPlacementLeader($order->leaderNodeId, $order->term);
    }

    /**
     * @param ClusterPlacement $placement Master placement that follows leadership
     * @param float $now Explicit tick time shared with the leadership observer
     * @param list<int> $lostTerms Terms recorded by the observer when the master steps down
     * @return ClusterCoordinator Coordinator installed in the master peer server and context
     */
    private function installCoordinator(ClusterPlacement $placement, float &$now, array &$lostTerms): ClusterCoordinator
    {
        return $this->network->within('a', function () use ($placement, &$now, &$lostTerms): ClusterCoordinator {
            $observer = $this->createStub(LeadershipObserver::class);
            $observer->method('onBecameLeader')->willReturnCallback(static function (int $term) use ($placement, &$now): void {
                $placement->onBecameLeader($now, $term);
            });
            $observer->method('onLostLeadership')->willReturnCallback(static function (int $term) use ($placement, &$lostTerms): void {
                $lostTerms[] = $term;
                $placement->onLostLeadership();
            });
            Hilos::$cluster->registerLeadershipObserver($observer);
            $server = $this->network->server('a');
            $coordinator = PeerTestVoting::coordinator(
                new ClusterConsensusConfig('a', ['a'], 1, 1000, 1000, 100),
                $server,
                Hilos::$cluster->leadershipObserver(),
            );
            Closure::bind(static function () use ($server, $coordinator): void {
                $server->coordinator = $coordinator;
            }, null, PeerServer::class)();
            Hilos::$cluster->registerLeadership($coordinator);

            return $coordinator;
        });
    }

    /**
     * Apply any deferred election reset, then pass the configured one-second deadline.
     *
     * @param ClusterCoordinator $coordinator Master whose election should be due
     * @param float $now Explicit tick time advanced by this turn
     */
    private function tickElection(ClusterCoordinator $coordinator, float &$now): void
    {
        $this->network->within('a', static function () use ($coordinator, &$now): void {
            $coordinator->tick($now);
            $now += 2.0;
            $coordinator->tick($now);
        });
    }
}
