<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Closure;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\DbSyncSink;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementQueryDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementReportDTO;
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
use Hilos\Hilos;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Hilos\Tests\Unit\Cluster\Placement\PlaceRequestFixture;

/** Observe the term floor between the slave's handshake and the next election tick. */
final class PeerServerTermFloorTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;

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
        }
        self::assertSame(['s'], $this->network->server('a')->linkedNodeIds());
        self::assertSame(['a'], $this->network->server('s')->linkedNodeIds());
        $afterHandshake = [
            'term after handshake' => $coordinator->term(),
            'leader after handshake' => $coordinator->amLeader(),
            'terms lost at handshake' => $lostTerms,
        ];
        $handshakeJournalSize = count($this->network->journal());

        $this->tickElection($coordinator, $now);
        $this->network->run();
        $this->network->within('a', static fn () => $masterPlacement->tick($now));
        $this->network->run();

        $journal = $this->network->journal();
        $queryTerms = [];
        foreach ($pipe->deliveredFrames('a') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerPlacementQueryDTO) {
                $queryTerms[] = $frame->authorityTerm;
            }
        }
        self::assertSame([6], $queryTerms);
        $rebuildFrames = [
            'p1 a>s ' . PeerPlacementQueryDTO::MESSAGE_TYPE,
            'p1 s>a ' . PeerPlacementReportDTO::MESSAGE_TYPE,
        ];
        $adopted = $masterPlacement->registry()->get('render:9');
        self::assertSame([
            'term after handshake' => 5,
            'leader after handshake' => false,
            'terms lost at handshake' => $electBeforeJoin ? [1] : [],
            'query to the slave before the election' => false,
            'elected term' => 6,
            'leader after election' => true,
            'rebuild frames after election' => $rebuildFrames,
            'adopted host' => 's',
            'adopted order' => $oldOrder->toArray(),
            'sent a place order' => false,
        ], [
            ...$afterHandshake,
            'query to the slave before the election' => in_array(
                'p1 a>s ' . PeerPlacementQueryDTO::MESSAGE_TYPE,
                array_slice($journal, 0, $handshakeJournalSize),
                true,
            ),
            'elected term' => $coordinator->term(),
            'leader after election' => $coordinator->amLeader(),
            'rebuild frames after election' => array_values(array_intersect(array_slice($journal, $handshakeJournalSize), $rebuildFrames)),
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
        $this->network->within('s', static fn () => PlaceRequestFixture::receive($slave, 'old', $order));
        $now = 1000.0;
        $lostTerms = [];
        $coordinator = $this->installCoordinator($this->installPlacement('a'), $now, $lostTerms);
        $this->tickElection($coordinator, $now);
        self::assertTrue($coordinator->amLeader());
        // The election adds its addressed refusal snapshot before the rebuild query behind the full replay.
        self::assertSame($last + 4, $sender->session->counters()->sent);
        $second = $this->network->link('a', 's', self::WINDOW_PART_BYTES);
        $this->network->run();

        self::assertSame([1], $lostTerms);
        self::assertSame(5, $coordinator->term());
        self::assertFalse($coordinator->amLeader());
        self::assertSame($sender, $this->session('a', 's'));
        self::assertFalse($second->isCut());
        $this->assertWindowAndBootstrap($second, $prefix, count($ids), [
            PeerTopicChangeDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE, PeerTopicSnapshotDTO::MESSAGE_TYPE,
            PeerPlacementQueryDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE, PeerPlacementReportDTO::MESSAGE_TYPE,
        ]);
        self::assertContains((new PeerSessionAckDTO($last + 6))->toJson(), $second->deliveredFrames('s'));
        $snapshots = array_values(array_filter(array_map(PeerDTO::fromWire(...), $second->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO));
        self::assertEquals([new PeerTopicSnapshotDTO(PeerTopicName::RtClaimRefusals, 1, new RtClaimRefusalsPicture([]))], $snapshots);
    }

    public function testReplacingAnOfflinePeersWriterRestoresMembershipWithoutAdoptingItsTerm(): void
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
        self::assertSame(0, $coordinator->term());
        self::assertContains('p2 a>s ' . PeerPlacementReportDTO::MESSAGE_TYPE, $this->network->journal());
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

            return $placement;
        });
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
            $coordinator = new ClusterCoordinator(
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
