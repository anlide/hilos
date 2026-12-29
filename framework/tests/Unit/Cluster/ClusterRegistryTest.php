<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster;

use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterNode;
use Hilos\Cluster\ClusterRegistry;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Cluster\Placement\NodePlacementReading;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the master-owned in-memory cluster membership registry (HIL-178).
 */
final class ClusterRegistryTest extends TestCase
{
    public function testSeedLocalHoldsTheLocalNodeOnline(): void
    {
        $registry = new ClusterRegistry();
        $registry->seedLocal(NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, ['gpu-local']), NodePlacementModeState::initial(), 100.0);

        $snapshot = $registry->snapshot();

        $this->assertCount(1, $snapshot);
        $this->assertSame('node-a', $snapshot[0]->nodeId);
        $this->assertTrue($snapshot[0]->online);
        $this->assertSame(1, $registry->version());
    }

    public function testSeedLocalKeepsTheAdvertisedAddress(): void
    {
        $registry = new ClusterRegistry();
        $registry->seedLocal(
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, [], PeerAddress::fromString('10.0.0.1:8095')),
            NodePlacementModeState::initial(),
            100.0,
        );

        $this->assertSame('10.0.0.1:8095', $registry->snapshot()[0]->address?->toString());
    }

    public function testRecordPeerAddsAndDedupesIdenticalRefresh(): void
    {
        $registry = new ClusterRegistry();
        $registry->seedLocal(NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []), NodePlacementModeState::initial(), 100.0);
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 101.0);

        $this->assertCount(2, $registry->snapshot());
        $this->assertSame(2, $registry->version());

        // Re-recording an identical peer is a no-op: no new row, no version bump.
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 105.0);

        $this->assertCount(2, $registry->snapshot());
        $this->assertSame(2, $registry->version());
    }

    public function testRecordPeerBumpsOnMeaningfulChange(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 100.0);
        $this->assertSame(1, $registry->version());

        // A changed capability set is a meaningful change: replace and bump.
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu', 'gpu-local']), 105.0);

        $this->assertCount(1, $registry->snapshot());
        $this->assertSame(2, $registry->version());
        $this->assertSame(['cpu', 'gpu-local'], $this->findNode($registry, 'node-b')->capabilities);
    }

    public function testMergeReportsWhetherItChanged(): void
    {
        $registry = new ClusterRegistry();

        $this->assertTrue($registry->merge(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), true, 100.0));
        $this->assertFalse($registry->merge(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), true, 101.0));
        $this->assertTrue($registry->merge(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), false, 102.0));
    }

    public function testMarkOfflineFlipsOnlineAndBumpsVersion(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), 100.0);

        $registry->markOffline('node-b', 110.0);

        $nodeB = $this->findNode($registry, 'node-b');
        $this->assertFalse($nodeB->online);
        $this->assertSame('Node node-b', $nodeB->name);
        $this->assertSame(110.0, $nodeB->lastSeen);
        $this->assertSame(2, $registry->version());
    }

    public function testWritersKeepTheirStorageWhileARegistryVisitIsParked(): void
    {
        $registry = new ClusterRegistry();
        for ($index = 0; $index < 4080; ++$index) {
            $id = 'member-' . $index;
            $registry->recordPeer(NodeIdentity::of($id, $id, NodeRole::Master, []), 100.0);
        }
        $old = $registry->visitNodes();
        $old->rewind();
        self::assertSame('member-0', $old->current()->nodeId);
        $before = memory_get_usage();
        $registry->mergeMembership(NodeIdentity::of('member-1', 'Renamed', NodeRole::Master, []), 101.0);
        $registry->markOffline('member-2', 101.0);
        $registry->merge(NodeIdentity::of('new-member', 'New member', NodeRole::Master, []), true, 101.0);
        $writerBytes = memory_get_usage() - $before;
        self::assertLessThan(16 * 1024, $writerBytes);
        $old->next();
        self::assertFalse($old->valid());

        $visits = 0;
        foreach ($registry->visitNodes() as $node) {
            ++$visits;
        }
        self::assertSame(4081, $visits);
        self::assertSame('new-member', $node->nodeId);
        self::assertSame('Renamed', $registry->node('member-1')?->name);
        self::assertFalse($registry->isOnline('member-2'));
    }

    public function testMarkOfflineIsNoOpForUnknownOrAlreadyOffline(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), 100.0);
        $registry->markOffline('node-b', 110.0);
        $versionAfterOffline = $registry->version();

        $registry->markOffline('node-x', 120.0); // unknown
        $registry->markOffline('node-b', 130.0); // already offline

        $this->assertSame($versionAfterOffline, $registry->version());
    }

    public function testMergeMembershipRecordsAnUnknownNodeKnownButNotSeen(): void
    {
        $registry = new ClusterRegistry();

        $this->assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 100.0));

        $nodeB = $this->findNode($registry, 'node-b');
        $this->assertFalse($nodeB->online, 'A node heard of only from a neighbour is not seen yet (HIL-1059)');
        $this->assertSame(['cpu'], $nodeB->capabilities);
        $this->assertSame(100.0, $nodeB->lastSeen, 'The moment this node learned of it');
        $this->assertSame(1, $registry->version());
    }

    public function testMergeMembershipOfAnUnchangedOnlineNodeChangesNothing(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 100.0);

        $this->assertFalse($registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 105.0));

        $nodeB = $this->findNode($registry, 'node-b');
        $this->assertTrue($nodeB->online);
        $this->assertSame(100.0, $nodeB->lastSeen);
        $this->assertSame(1, $registry->version());
    }

    public function testMergeMembershipTakesANewMakeUpAndKeepsTheLiveness(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 100.0);
        $address = PeerAddress::fromString('10.0.0.2:9000');

        $this->assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['gpu-local']), 101.0));
        $this->assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['gpu-local'], $address), 102.0));
        $this->assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, ['gpu-local'], $address), 103.0));

        $nodeB = $this->findNode($registry, 'node-b');
        $this->assertSame(NodeRole::Master, $nodeB->role);
        $this->assertSame(['gpu-local'], $nodeB->capabilities);
        $this->assertSame('10.0.0.2:9000', $nodeB->address?->toString());
        $this->assertTrue($nodeB->online, 'Gossip changes what a node is made of, never whether it is alive');
        $this->assertSame(100.0, $nodeB->lastSeen);
        $this->assertSame(4, $registry->version());
    }

    public function testMergeMembershipNeverBringsAnOfflineNodeOnline(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 100.0);
        $registry->markOffline('node-b', 110.0);

        $this->assertFalse($registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['cpu']), 120.0));
        $this->assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, ['gpu-local']), 130.0));

        $nodeB = $this->findNode($registry, 'node-b');
        $this->assertFalse($nodeB->online);
        $this->assertSame(['gpu-local'], $nodeB->capabilities);
        $this->assertSame(110.0, $nodeB->lastSeen);
    }

    public function testMergeTreatsARenameAsAMeaningfulChange(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'First name', NodeRole::Slave, []), 100.0);
        $renamed = NodeIdentity::of('node-b', 'Новое имя', NodeRole::Slave, []);

        $this->assertTrue($registry->merge($renamed, true, 105.0));
        $this->assertSame('Новое имя', $this->findNode($registry, 'node-b')->name);
        $this->assertSame(2, $registry->version());
        $this->assertFalse($registry->merge($renamed, true, 110.0));
        $this->assertSame(2, $registry->version());
    }

    public function testMembershipRenamePreservesOnlineStatusAndLastSeen(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'First name', NodeRole::Slave, []), 100.0);
        $renamed = NodeIdentity::of('node-b', 'Second name', NodeRole::Slave, []);

        $this->assertTrue($registry->mergeMembership($renamed, 105.0));
        $node = $this->findNode($registry, 'node-b');
        $this->assertSame('Second name', $node->name);
        $this->assertTrue($node->online);
        $this->assertSame(100.0, $node->lastSeen);
        $this->assertSame(2, $registry->version());
        $this->assertFalse($registry->mergeMembership($renamed, 110.0));
        $this->assertSame(2, $registry->version());

        $registry->markOffline('node-b', 120.0);
        $this->assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Third name', NodeRole::Slave, []), 130.0));
        $offline = $this->findNode($registry, 'node-b');
        $this->assertSame('Third name', $offline->name);
        $this->assertFalse($offline->online);
        $this->assertSame(120.0, $offline->lastSeen);
        $this->assertSame(4, $registry->version());
    }

    public function testANodesStatementConfirmsItsPlacementMode(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), 100.0);
        $this->assertSame(NodePlacementReading::Unknown, $registry->placementReading('node-b'), 'A handshake says nothing of the mode');

        $this->assertTrue($registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 101.0));

        $this->assertSame(NodePlacementReading::Blocked, $registry->placementReading('node-b'));
        $this->assertSame(4, $this->findNode($registry, 'node-b')->placementRevision);
        $this->assertSame(101.0, $this->findNode($registry, 'node-b')->lastSeen);
        $this->assertSame(2, $registry->version());

        $this->assertFalse($registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 102.0));
        $this->assertSame(2, $registry->version());

        $this->assertTrue($registry->notePlacementMode('node-b', NodePlacementMode::Open, 5, 103.0));
        $this->assertSame(NodePlacementReading::Open, $registry->placementReading('node-b'));
        $this->assertSame(3, $registry->version());
    }

    public function testADepartureKeepsThePlacementModeAndTakesItsConfirmation(): void
    {
        $registry = new ClusterRegistry();
        $peer = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []);
        $registry->recordPeer($peer, 100.0);
        $registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 101.0);

        $registry->markOffline('node-b', 110.0);
        $this->assertBlockedWithoutConfirmation($registry);

        $registry->recordPeer($peer, 120.0);
        $this->assertTrue($registry->isOnline('node-b'));
        $this->assertBlockedWithoutConfirmation($registry);

        $registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 121.0);
        $registry->merge($peer, false, 130.0);
        $this->assertBlockedWithoutConfirmation($registry);
    }

    public function testAnEarlierRevisionThanTheOneKnownIsNoConfirmation(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), 100.0);
        $registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 101.0);

        $this->assertTrue($registry->notePlacementMode('node-b', NodePlacementMode::Open, 3, 102.0));

        $this->assertBlockedWithoutConfirmation($registry);
        $this->assertSame(3, $this->findNode($registry, 'node-b')->placementStatedRevision);
        $this->assertEquals(
            new NodePlacementModeState(NodePlacementMode::Open, 3),
            $this->findNode($registry, 'node-b')->placementStatement(),
            'What the node states instead is kept beside the mode it once stated',
        );

        $this->assertTrue($registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 3, 103.0), 'Another mode is another statement');
        $this->assertSame(NodePlacementMode::Blocked, $this->findNode($registry, 'node-b')->placementStatedMode);
        $this->assertBlockedWithoutConfirmation($registry);

        $registry->markOffline('node-b', 110.0);
        $this->assertNull($this->findNode($registry, 'node-b')->placementStatement(), 'The statement goes with its session');
    }

    public function testAWithdrawnStatementLeavesTheModeKnown(): void
    {
        $registry = new ClusterRegistry();
        $registry->recordPeer(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), 100.0);
        $registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 101.0);

        $this->assertTrue($registry->withdrawPlacementStatement('node-b'));

        $this->assertBlockedWithoutConfirmation($registry);
        $this->assertTrue($registry->isOnline('node-b'));
        $this->assertSame(3, $registry->version());
        $this->assertFalse($registry->withdrawPlacementStatement('node-b'));
        $this->assertSame(3, $registry->version());
    }

    public function testNewsOfWhatANodeIsMadeOfTouchesNoPlacementMode(): void
    {
        $registry = new ClusterRegistry();
        $registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), 100.0);
        // The first picture of a session can come before its handshake completes.
        $registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 101.0);

        $registry->merge(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), true, 102.0);
        $this->assertSame(NodePlacementReading::Blocked, $registry->placementReading('node-b'));

        $registry->mergeMembership(NodeIdentity::of('node-b', 'Renamed', NodeRole::Slave, ['gpu-local']), 103.0);
        $this->assertSame('Renamed', $this->findNode($registry, 'node-b')->name);
        $this->assertSame(NodePlacementReading::Blocked, $registry->placementReading('node-b'));
        $this->assertSame(4, $this->findNode($registry, 'node-b')->placementRevision);
    }

    public function testAnUnknownNodeHasNoPlacementMode(): void
    {
        $registry = new ClusterRegistry();

        $this->assertFalse($registry->notePlacementMode('node-x', NodePlacementMode::Open, 1, 100.0));
        $this->assertFalse($registry->withdrawPlacementStatement('node-x'));

        $this->assertSame(NodePlacementReading::Unknown, $registry->placementReading('node-x'));
        $this->assertSame([], $registry->snapshot());
        $this->assertSame(0, $registry->version());
    }

    public function testTheLocalNodeAlwaysConfirmsItsPlacementMode(): void
    {
        $registry = new ClusterRegistry();
        $self = NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []);

        $this->assertTrue($registry->seedLocal($self, new NodePlacementModeState(NodePlacementMode::Blocked, 4), 100.0));
        $this->assertSame(NodePlacementReading::Blocked, $registry->placementReading('node-a'));
        $this->assertFalse($registry->seedLocal($self, new NodePlacementModeState(NodePlacementMode::Blocked, 4), 101.0));
        $this->assertSame(1, $registry->version());

        $this->assertTrue($registry->seedLocal($self, new NodePlacementModeState(NodePlacementMode::Open, 5), 102.0));
        $this->assertSame(NodePlacementReading::Open, $registry->placementReading('node-a'));
        $this->assertSame(5, $this->findNode($registry, 'node-a')->placementRevision);
        $this->assertSame(2, $registry->version());
    }

    public function testADirectObservationKeepsTheCurrentAndThePreviousStart(): void
    {
        $registry = new ClusterRegistry();
        $peer = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []);

        $this->assertTrue($registry->merge($peer, true, 100.0, 'start-1'));
        $this->assertStarts($registry, 'start-1', null);
        $this->assertFalse($registry->merge($peer, true, 101.0, 'start-1'), 'The same run is no news');
        $this->assertFalse($registry->merge($peer, true, 102.0), 'An observation that names no start takes none away');
        $this->assertFalse($registry->merge($peer, true, 103.0, ''), 'An empty start names none');
        $this->assertStarts($registry, 'start-1', null);
        $this->assertSame(1, $registry->version());

        $registry->markOffline('node-b', 110.0);
        $this->assertStarts($registry, null, null);
        $this->assertTrue($registry->merge($peer, true, 120.0, 'start-1'));
        $this->assertStarts($registry, 'start-1', null);

        $registry->markOffline('node-b', 130.0);
        $this->assertTrue($registry->merge($peer, true, 140.0, 'start-2'));
        $this->assertStarts($registry, 'start-2', 'start-1');
        $registry->markOffline('node-b', 150.0);
        $this->assertStarts($registry, null, 'start-1');

        $registry->recordPeer($peer, 160.0, 'start-3');
        $this->assertStarts($registry, 'start-3', 'start-2');
        $this->assertTrue($registry->merge($peer, true, 170.0, 'start-4'), 'Another run is news even with no departure before it');
        $this->assertStarts($registry, 'start-4', 'start-3');
        $this->assertTrue($registry->merge($peer, false, 180.0));
        $this->assertStarts($registry, null, 'start-3');
    }

    public function testANewStartIsTheSameNodeWithTheBlockItHad(): void
    {
        $registry = new ClusterRegistry();
        $self = NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []);
        $peer = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []);
        $blocked = new NodePlacementModeState(NodePlacementMode::Blocked, 4);
        $registry->seedLocal($self, $blocked, 100.0);
        $this->assertTrue($registry->seedLocal($self, $blocked, 101.0, 'local-start'));
        $this->assertFalse($registry->seedLocal($self, $blocked, 102.0), 'A repeated seed that names no start keeps the one recorded');
        $registry->merge($peer, true, 103.0, 'start-1');
        $registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 104.0);
        $this->assertStarts($registry, 'start-1', null);

        $registry->markOffline('node-b', 110.0);
        $registry->merge($peer, true, 120.0, 'start-2');

        $this->assertSame(['node-a', 'node-b'], array_column($registry->snapshot(), 'nodeId'));
        $this->assertSame(['node-a', 'node-b'], iterator_to_array($registry->knownNodeIds(), false));
        $this->assertSame('local-start', $this->findNode($registry, 'node-a')->start);
        $this->assertStarts($registry, 'start-2', 'start-1');
        $this->assertBlockedWithoutConfirmation($registry);
    }

    public function testNewsOfWhatANodeIsMadeOfTouchesNoStart(): void
    {
        $registry = new ClusterRegistry();
        $registry->mergeMembership(NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []), 100.0);
        $this->assertStarts($registry, null, null);
        $peer = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Slave, []);
        $registry->merge($peer, true, 101.0, 'start-1');
        $registry->markOffline('node-b', 102.0);
        $registry->merge($peer, true, 103.0, 'start-2');

        $this->assertTrue($registry->mergeMembership(NodeIdentity::of('node-b', 'Renamed', NodeRole::Slave, []), 104.0));

        $this->assertSame('Renamed', $this->findNode($registry, 'node-b')->name);
        $this->assertStarts($registry, 'start-2', 'start-1');
    }

    public function testABrowserEntranceHoldsUntilTheNodeGoesOfflineAndIsNoFactOfPlacement(): void
    {
        $registry = new ClusterRegistry();
        $this->assertFalse($registry->noteBrowserEntrance('node-b', BrowserEntranceState::Open), 'An unknown node has no record to carry it');
        $peer = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []);
        $registry->mergeMembership($peer, 100.0);
        // The first picture of a session can come before its handshake completes.
        $this->assertTrue($registry->noteBrowserEntrance('node-b', BrowserEntranceState::Starting));
        $registry->recordPeer($peer, 101.0, 'start-1');
        $this->assertSame(BrowserEntranceState::Starting, $this->findNode($registry, 'node-b')->browserEntrance);

        $version = $registry->version();
        $placementVersion = $registry->placementVersion();
        $this->assertTrue($registry->noteBrowserEntrance('node-b', BrowserEntranceState::Open));
        $this->assertFalse($registry->noteBrowserEntrance('node-b', BrowserEntranceState::Open));
        $this->assertSame($version + 1, $registry->version());
        $this->assertSame($placementVersion, $registry->placementVersion());
        $this->assertSame(101.0, $this->findNode($registry, 'node-b')->lastSeen);

        $registry->notePlacementMode('node-b', NodePlacementMode::Blocked, 4, 102.0);
        $registry->mergeMembership(NodeIdentity::of('node-b', 'Renamed', NodeRole::Master, ['gpu-local']), 103.0);
        $registry->withdrawPlacementStatement('node-b');
        $this->assertSame('Renamed', $this->findNode($registry, 'node-b')->name);
        $this->assertSame(BrowserEntranceState::Open, $this->findNode($registry, 'node-b')->browserEntrance);

        $registry->markOffline('node-b', 110.0);
        $this->assertNull($this->findNode($registry, 'node-b')->browserEntrance);
        $registry->recordPeer($peer, 120.0, 'start-1');
        $this->assertNull($this->findNode($registry, 'node-b')->browserEntrance, 'A return alone says nothing of the entrance');
    }

    public function testTheLocalNodeKeepsItsBrowserEntranceAcrossSeeds(): void
    {
        $registry = new ClusterRegistry();
        $self = NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []);
        $registry->seedLocal($self, NodePlacementModeState::initial(), 100.0);
        $registry->noteBrowserEntrance('node-a', BrowserEntranceState::Open);

        $this->assertTrue($registry->seedLocal($self, new NodePlacementModeState(NodePlacementMode::Blocked, 4), 101.0, 'local-start'));

        $node = $this->findNode($registry, 'node-a');
        $this->assertSame([NodePlacementMode::Blocked, 'local-start'], [$node->placementMode, $node->start]);
        $this->assertSame(BrowserEntranceState::Open, $node->browserEntrance);
    }

    /**
     * @param ClusterRegistry $registry Registry holding node-b
     * @param ?string $start Start expected of its current session
     * @param ?string $previousStart Start expected of the run before
     */
    private function assertStarts(ClusterRegistry $registry, ?string $start, ?string $previousStart): void
    {
        $node = $this->findNode($registry, 'node-b');
        $this->assertSame([$start, $previousStart], [$node->start, $node->previousStart]);
    }

    private function assertBlockedWithoutConfirmation(ClusterRegistry $registry): void
    {
        $node = $this->findNode($registry, 'node-b');
        $this->assertSame(NodePlacementMode::Blocked, $node->placementMode);
        $this->assertSame(4, $node->placementRevision);
        $this->assertFalse($node->placementConfirmed());
        $this->assertSame(NodePlacementReading::Unknown, $registry->placementReading('node-b'));
    }

    private function findNode(ClusterRegistry $registry, string $nodeId): ClusterNode
    {
        foreach ($registry->snapshot() as $node) {
            if ($node->nodeId === $nodeId) {
                return $node;
            }
        }

        $this->fail("Node {$nodeId} not found in registry snapshot");
    }
}
