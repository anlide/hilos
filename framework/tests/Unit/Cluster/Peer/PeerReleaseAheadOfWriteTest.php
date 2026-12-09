<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\LeadershipObserver;
use Hilos\Cluster\MembershipObserver;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerAgentRestartDTO;
use Hilos\Cluster\Peer\DTO\PeerAgentStatusDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacementVerdictDTO;
use Hilos\Cluster\Peer\DTO\PeerPongDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRtSyncStreamDTO;
use Hilos\Cluster\Peer\DTO\PeerStopAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSession;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\NodeCapacities;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Placement\ResourceProfile;
use Hilos\Cluster\RtSyncSink;
use Hilos\Constants\EnvConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamSettle;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Tests\Unit\Cluster\Placement\NativePlacementExecutor;
use Hilos\TruthSource\RtNodeSourceMap;
use Hilos\TruthSource\RtReplicaOriginMap;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/** Placement and membership traffic through an elected master's live session to its host. */
final class PeerReleaseAheadOfWriteTest extends TestCase
{
    use PeerResendWindowScenario;

    private ScriptedPeerNetwork $network;
    private ScriptedPeerPipe $hostPipe;
    private ScriptedPeerPipe $voterPipe;
    private PeerNodeSession $hostSession;
    private ClusterCoordinator $leader;
    private NativePlacementExecutor $executor;
    private ClusterCoordinator $voter;
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork(useConfiguredLiveness: true);
        $capacity = [ResourceProfile::RESOURCE_SLOTS . NodeCapacities::CAPACITY_SEPARATOR . '2'];
        $this->network->addNode('l');
        $this->network->addNode('v', capabilities: $capacity);
        $this->network->addNode('h', NodeRole::Slave, $capacity);
        $this->executor = new NativePlacementExecutor();
        $this->network->within('h', function (): void {
            Hilos::$cluster->registerPlacementExecutor($this->executor);
            $server = $this->network->server('h');
            new ReflectionMethod($server, 'onStart')->invoke($server);
            $sink = $this->createStub(RtSyncSink::class);
            $sink->method('captureRtSyncReceipt')->willReturnCallback(static fn (string $node) =>
                new RtReplicaOriginMap()->captureConfirmation($node, new RtNodeSourceMap()));
            $sink->method('applyRemoteRtSync')->willReturnCallback(static fn (string $node, string $type, SignalDTO $signal) =>
                RtSyncStreamSettle::settle($signal->data, true));
            Hilos::$cluster->registerRtSyncSink($sink);
        });
        $this->voterPipe = $this->network->link('l', 'v');
        $this->hostPipe = $this->network->link('l', 'h');
        $this->network->run();
        $this->hostSession = $this->session('l', 'h');
        $this->leader = $this->coordinator('l');
        $this->voter = $this->coordinator('v');
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    public function testQuorumLossReleasesTheHostBeforeTheWriteAndLateOrdersCannotRestoreAuthority(): void
    {
        $this->electLeader();
        $first = new PeerPlaceAgentDTO('render', '1', new PlacementId('l', 1, 1));
        $this->send($first);
        $this->network->run();
        self::assertSame([['render', '1']], $this->executor->executed);
        $this->holdWriteCredit();
        $place = new PeerPlaceAgentDTO('render', '2', new PlacementId('l', 1, 2));
        $stop = new PeerStopAgentDTO('render', '1', 1, 'late', $first->placementId);
        $this->send($place);
        $this->send($stop);
        $beforeLoss = count($this->hostPipe->deliveredFrames('l'));
        $this->voterPipe->cut();
        $this->network->run();
        $this->network->outlast('l', 'v');
        $this->network->within('l', fn () => $this->leader->tick($this->now));
        $this->network->run();

        self::assertFalse($this->leader->hasQuorum());
        self::assertFalse($this->leader->amLeader());
        self::assertTrue($this->hostSession->rtSyncStream()->isWriting());
        self::assertTrue($this->hostSession->waitsForPlacementTurn());
        self::assertNull($this->network->within('h', static fn () => Hilos::$cluster->placement()->knownLeaderId()));
        self::assertEquals([$first], $this->placementCommands());
        self::assertEquals([new MembershipLeadershipClaim(1, false)], $this->claimsSince($beforeLoss));

        $this->hostPipe->release('h');
        $this->network->run();
        self::assertFalse($this->hostSession->rtSyncStream()->isWriting());
        self::assertEquals([$first, $place, $stop], $this->placementCommands());
        self::assertSame([['render', '1']], $this->executor->executed);
        self::assertSame([], $this->executor->revoked);
    }

    public function testTheHostedCopyFencesBeforeTheNextLeaderPlacesItAtThirteenSeconds(): void
    {
        $this->network->addNode('n');
        $this->coordinator('n');
        $this->masterPlacement('n', new NativePlacementExecutor());
        $original = $this->masterPlacement('l', new NativePlacementExecutor());
        $nextExecutor = new NativePlacementExecutor();
        $successor = $this->masterPlacement('v', $nextExecutor);
        $toHost = $this->network->link('v', 'h');
        $repairLoop = new EventLoop();
        $author = $this->session('h', 'l')->placementTopic(PeerTopicName::HostedAgents);
        try {
            $author->bind($repairLoop);
            $this->network->run();
            $this->network->within('h', $repairLoop->tick(...));
            $this->network->run();
        } finally {
            $author->bind(null);
            $repairLoop->close();
        }
        self::assertNotNull($this->session('l', 'h')->placementTopic(PeerTopicName::HostedAgents)?->freshPicture());
        $this->electLeader();
        $this->network->within('l', function () use ($original): void {
            $this->leader->tick($this->now);
            $original->tick($this->now);
            $original->placeAgentOnNode('render', '1', 'h');
        });
        $this->network->run();
        $this->network->within('l', function () use ($original): void {
            $original->tick($this->now);
            $original->tick($this->now);
        });
        $this->network->run();
        $this->network->within('v', fn () => $successor->tick($this->now));
        self::assertSame([['render', '1']], $this->executor->executed);
        $copy = $successor->placementSnapshot()?->records[0];
        self::assertSame('h', $copy?->nodeId);
        self::assertSame(PlacementState::Started, $copy->state);
        $this->network->link('v', 'n');
        $this->network->run();

        // Separate the majority (V, N) from L and H while keeping L's write to H connected.
        $this->holdWriteCredit(10);
        $start = $this->now;
        $voting = $this->session('l', 'v');
        $lastHeard = new ReflectionProperty($voting->writer(), 'lastHeardAt')->getValue($voting->writer());
        $this->voterPipe->cut();
        $toHost->cut();
        $this->network->run();
        self::assertSame($lastHeard + 5.0, $voting->disconnectDeadline);
        $this->now = $start + 4.999;
        $this->network->within('l', function () use ($voting, $lastHeard): void {
            $server = $this->network->server('l');
            new ReflectionMethod($server, 'expireSession')->invoke($server, $voting, $voting->disconnectGeneration, $lastHeard + 4.999);
            $this->leader->tick($this->now);
        });
        self::assertTrue($this->leader->amLeader());
        $this->pulseDuringWrite('before-loss');

        $beforeLoss = count($this->hostPipe->deliveredFrames('l'));
        $this->now = $start + 5.0;
        $this->network->outlast('l', 'v');
        $this->network->outlast('v', 'h');
        $this->network->outlast('v', 'l');
        $this->network->within('l', fn () => $this->leader->tick($this->now));
        $beforeRelease = hrtime(true) / 1e9;
        $this->network->run();
        $afterRelease = hrtime(true) / 1e9;
        self::assertEquals([new MembershipLeadershipClaim(1, false)], $this->claimsSince($beforeLoss));
        self::assertTrue($this->hostSession->rtSyncStream()->isWriting());
        self::assertFalse($this->leader->amLeader());
        self::assertFalse($this->leader->hasQuorum());
        $host = $this->network->within('h', static fn () => Hilos::$cluster->placement());
        self::assertNull($this->network->within('h', $host->knownLeaderId(...)));
        $fence = new ReflectionProperty($host, 'selfFenceDeadline')->getValue($host);
        self::assertGreaterThanOrEqual($beforeRelease + 6.0, $fence);
        self::assertLessThanOrEqual($afterRelease + 6.0, $fence);
        $this->network->within('v', fn () => $this->voter->tick($this->now));
        $this->network->run();
        self::assertTrue($this->voter->amLeader());
        self::assertSame(2, $this->voter->term());
        self::assertSame([], $nextExecutor->executed);

        $this->now = $start + 9.0;
        $this->network->within('v', fn () => $successor->tick($this->now));
        $this->pulseDuringWrite('after-eight-seconds');
        $this->now = $start + 10.999;
        $this->network->within('h', static fn () => $host->tick($fence - 0.001));
        $this->network->within('v', fn () => $successor->tick($this->now));
        self::assertSame([], $this->executor->revoked);
        self::assertSame([], $nextExecutor->executed);
        $this->now = $start + 11.0;
        $this->network->within('h', static fn () => $host->tick($fence));
        self::assertSame([['render', '1']], $this->executor->revoked);

        $this->now = $start + 12.999;
        $this->pulseDuringWrite('before-takeover');
        $this->network->within('v', fn () => $successor->tick($this->now));
        self::assertSame([], $nextExecutor->executed);
        $nextExecutor->executing = function (): void {
            self::assertSame($this->executor->executed, $this->executor->revoked);
        };
        $this->now = $start + 13.0;
        $this->network->within('v', fn () => $successor->tick($this->now));
        self::assertSame([['render', '1']], $nextExecutor->executed);
        self::assertSame('v', $successor->registry()->get('render:1')?->nodeId);
        self::assertTrue($this->hostSession->rtSyncStream()->isWriting());
        self::assertNotContains(true, array_column($this->rtParts(), 'final'));
        $this->hostPipe->release('h');
        $this->network->run();
        $parts = $this->rtParts();
        self::assertTrue($parts[array_key_last($parts)]->final);
        self::assertFalse($this->hostSession->rtSyncStream()->isWriting());
    }

    public function testStopPassesAnOpenWriteUntilThereIsAPlaceToFollow(): void
    {
        $this->electLeader();
        $this->holdWriteCredit();
        $early = new PeerStopAgentDTO('render', '2', 1, 'before-place');
        $place = new PeerPlaceAgentDTO('render', '1', new PlacementId('l', 1, 1));
        $late = new PeerStopAgentDTO('render', '1', 1, 'after-place', $place->placementId);
        $this->send($early);
        $this->send($place);
        $this->send($late);
        $this->network->run();
        self::assertTrue($this->hostSession->waitsForPlacementTurn());
        self::assertEquals([$early], $this->placementCommands());
        $this->hostPipe->release('h');
        $this->network->run();
        self::assertFalse($this->hostSession->waitsForPlacementTurn());
        self::assertEquals([$early, $place, $late], $this->placementCommands());
        self::assertSame([['render', '1']], $this->executor->executed);
        self::assertContains(['render', '1'], $this->executor->revoked);
    }

    /** @param bool $place Whether the waiting frame also orders placement */
    #[TestWith([false], 'status of the first agent')]
    #[TestWith([true], 'place of the first agent')]
    public function testVerdictStopAndRestartFollowTheirAgentOrPlacementOrder(bool $place): void
    {
        $this->electLeader();
        $this->holdWriteCredit();
        $waiting = $place
            ? new PeerPlaceAgentDTO('render', '1', new PlacementId('l', 1, 1))
            : new PeerRequestOutcomeDTO(1, DeliveryOutcome::Done, reply: PeerAgentStatusDTO::started('render', '1', 1));
        $ordered = [];
        $write = function (PeerDTO $frame, string $label) use (&$ordered): void {
            $this->hostSession->writer()->sendPackedFrame($frame, $frame->toJson(),
                positionAssigned: static function (PeerSession $session, int $position) use (&$ordered, $label): void {
                    $ordered[$position] = $label;
                });
        };
        $write($waiting, 'first');
        foreach (['2', '1'] as $index) {
            $write(new PeerRequestOutcomeDTO((int)$index, DeliveryOutcome::Done,
                reply: PeerPlacementVerdictDTO::placed('render', $index, 'h')->withAuthorityTerm(1)), "verdict $index");
            $write(new PeerAgentRestartDTO("restart-$index", 'l', 'render', $index, 'h', false), "restart $index");
            $write(new PeerStopAgentDTO('render', $index, 1, "stop-$index"), "stop $index");
        }
        self::assertSame($place ? ['verdict 2'] : ['verdict 2', 'restart 2', 'stop 2'], array_values($ordered));
        $this->hostPipe->hold('l');
        $this->hostPipe->release('h');
        $this->network->run();
        self::assertSame($place
            ? ['verdict 2', 'first', 'restart 2', 'stop 2', 'verdict 1', 'restart 1', 'stop 1']
            : ['verdict 2', 'restart 2', 'stop 2', 'first', 'verdict 1', 'restart 1', 'stop 1'], array_values($ordered));
    }

    /**
     * @param int $from First frame index after the last live vote
     * @return list<MembershipLeadershipClaim> Claims actually delivered to the host
     */
    private function claimsSince(int $from): array
    {
        $claims = [];
        foreach (array_slice($this->hostPipe->deliveredFrames('l'), $from) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Membership
                && $frame->change->value instanceof MembershipLeadershipClaim) {
                $claims[] = $frame->change->value;
            }
        }
        return $claims;
    }

    /**
     * @param string $node Voting master whose observer drives placement on an election
     * @return ClusterCoordinator Coordinator registered with that master's peer server
     */
    private function coordinator(string $node): ClusterCoordinator
    {
        return $this->network->within($node, function () use ($node): ClusterCoordinator {
            $observer = $this->createStub(LeadershipObserver::class);
            $observer->method('onBecameLeader')->willReturnCallback(fn (int $term) =>
                Hilos::$cluster->placement()?->onBecameLeader($this->now, $term));
            $observer->method('onLostLeadership')->willReturnCallback(static fn () => Hilos::$cluster->placement()?->onLostLeadership());
            $server = $this->network->server($node);
            $config = new ClusterConsensusConfig($node, ['l', 'v', 'n'], 2,
                Hilos::$env[EnvConstants::CLUSTER_ELECTION_TIMEOUT_MIN_MS]->int(),
                Hilos::$env[EnvConstants::CLUSTER_ELECTION_TIMEOUT_MAX_MS]->int(),
                Hilos::$env[EnvConstants::CLUSTER_HEARTBEAT_INTERVAL_MS]->int(),
            );
            $coordinator = new ClusterCoordinator($config, $server, $observer);
            new ReflectionProperty($server, 'coordinator')->setValue($server, $coordinator);
            Hilos::$cluster->registerLeadership($coordinator);
            return $coordinator;
        });
    }

    private function electLeader(): void
    {
        $this->network->within('l', fn () => $this->leader->tick($this->now));
        $this->now += 3.0;
        $this->network->within('l', fn () => $this->leader->tick($this->now));
        $this->network->run();
        self::assertTrue($this->leader->amLeader());
        self::assertSame('l', $this->network->within('h', static fn () => Hilos::$cluster->placement()->knownLeaderId()));
    }

    /**
     * @param string $node Master participating in the rebuild
     * @param NativePlacementExecutor $executor Local worker recording placement and revocation
     * @return ClusterPlacement Placement attached to the master's peer and membership callbacks
     */
    private function masterPlacement(string $node, NativePlacementExecutor $executor): ClusterPlacement
    {
        return $this->network->within($node, function () use ($node, $executor): ClusterPlacement {
            $server = $this->network->server($node);
            $placement = new ClusterPlacement($node, $server, $executor);
            new ReflectionProperty($server, 'placement')->setValue($server, $placement);
            Hilos::$cluster->registerPlacement($placement);
            $server->registerHostedAgentsTopic($placement, rejoinStops: true);
            $server->registerPlacementViewTopic($placement);
            foreach ($server->activeLinkSnapshot() as $link) {
                $held = $link->nodeSession();
                $placement->openHostedStopSession($held);
                $server->startPlacementTopic($held, PeerTopicName::HostedAgents);
                $server->startPlacementTopic($held, PeerTopicName::PlacementView);
                $link->sendFrame(new PeerTopicResyncDTO(PeerTopicName::HostedAgents));
            }
            $observer = $this->createStub(MembershipObserver::class);
            $observer->method('onNodeLeft')->willReturnCallback(fn (ClusterNode $lost) => $placement->noteNodeOffline($lost->nodeId, $this->now));
            Hilos::$cluster->registerMembershipObserver($observer);
            return $placement;
        });
    }

    /** @param string $nonce Pulse that must return with the next RT credit */
    private function pulseDuringWrite(string $nonce): void
    {
        $this->send(new PeerPingDTO($nonce));
        $this->network->run();
        $this->hostPipe->release('h');
        $this->hostPipe->hold('h');
        $this->network->run();
        self::assertContains((new PeerPongDTO($nonce))->toJson(), $this->hostPipe->deliveredFrames('h'));
        self::assertTrue($this->hostSession->rtSyncStream()->isWriting());
    }

    /** @param int $fullParts Full RT payload parts before the final suffix */
    private function holdWriteCredit(int $fullParts = 1): void
    {
        $this->hostPipe->hold('h');
        $this->network->within('l', fn () => $this->hostSession->rtSyncStream()->send(
            new RtSyncCreatedSignalData('orders', 'large', ['body' => str_repeat('r', $fullParts * RtSyncStreamFrame::MAX_PART_BYTES)]), 'l',
        ));
        $this->network->run();
        $parts = $this->rtParts();
        self::assertCount(1, $parts);
        self::assertFalse($parts[0]->final);
        self::assertTrue($this->hostSession->rtSyncStream()->isWriting());
    }

    /** @return list<RtSyncStreamFrame> RT frames delivered to H on L's active write */
    private function rtParts(): array
    {
        $parts = [];
        foreach ($this->hostPipe->deliveredFrames('l') as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerRtSyncStreamDTO) {
                $parts[] = $frame->frame;
            }
        }
        return $parts;
    }

    /** @param PeerDTO $frame Command for the host */
    private function send(PeerDTO $frame): void
    {
        if ($frame instanceof PeerPlaceAgentDTO || $frame instanceof PeerStopAgentDTO) {
            $this->network->within('l', fn () => $this->network->server('l')->request('h', $frame, static function (): void {}));
            return;
        }
        self::assertTrue($this->network->within('l', fn () => $this->network->server('l')->sendToNode('h', $frame)));
    }

    /** @return list<PeerPlaceAgentDTO|PeerStopAgentDTO> Placement commands delivered to H */
    private function placementCommands(): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $this->hostPipe->deliveredFrames('l')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerPlaceAgentDTO || $frame instanceof PeerStopAgentDTO));
    }
}
