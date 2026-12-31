<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer\Topic;

use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\MembershipBrowserEntrance;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\MembershipPlacement;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Placement\NodePlacementMode;
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMembership;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;
use PHPUnit\Framework\TestCase;

final class MembershipTopicTest extends TestCase
{
    /** A quorum-only epoch leaves the publisher on its current version. */
    public function testMasterPublishesOnlyChangesOfItsLeadershipPair(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $topic = new MembershipTopic($local, NodePlacementModeState::initial(), static fn (): bool => false, static fn (): bool => false, null);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame([$local], $snapshot->picture->nodes);
        self::assertEquals(new MembershipLeadershipClaim(0, false), $snapshot->picture->leadership);
        foreach ([[0, false, 1], [1, false, 2], [1, true, 3], [1, true, 3], [1, false, 4], [2, false, 5]] as [$term, $leads, $version]) {
            $topic->publishLeadership($term, $leads);
            $snapshot = $topic->publisher->snapshot();
            self::assertSame($version, $snapshot->version);
            self::assertEquals(new MembershipLeadershipClaim($term, $leads), $snapshot->picture->leadership);
        }
    }

    /** Reload supplies the local record even on a node without a coordinator. */
    public function testSlavePublishesLocalConfigurationChangesWithNoLeadershipClaim(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Slave, [], null, 'local-start');
        $topic = new MembershipTopic($local, NodePlacementModeState::initial(), static fn (): bool => false, static fn (): bool => false, null);
        $topic->recordLocal($local);
        self::assertSame(1, $topic->publisher->snapshot()->version);

        $renamed = new PeerNodeEntry('a', 'Renamed', NodeRole::Slave, [], null, 'local-start');
        $topic->recordLocal($renamed);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame(2, $snapshot->version);
        self::assertSame([$renamed], $snapshot->picture->nodes);
        self::assertNull($snapshot->picture->leadership);
    }

    /** The mode read at startup opens the picture, and only a different mode or revision moves it on. */
    public function testPublishesOnlyChangesOfItsPlacementPair(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Slave, [], null);
        $start = new NodePlacementModeState(NodePlacementMode::Blocked, 3);
        $topic = new MembershipTopic($local, $start, static fn (): bool => false, static fn (): bool => false, null);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame(1, $snapshot->version);
        self::assertEquals(new MembershipPlacement(NodePlacementMode::Blocked, 3), $snapshot->picture->placement);
        foreach ([
            [NodePlacementMode::Blocked, 3, 1],
            [NodePlacementMode::Open, 4, 2],
            [NodePlacementMode::Open, 4, 2],
            [NodePlacementMode::Open, 5, 3],
            [NodePlacementMode::Blocked, 5, 4],
        ] as [$mode, $revision, $version]) {
            $topic->publishPlacement($mode, $revision);
            $snapshot = $topic->publisher->snapshot();
            self::assertSame($version, $snapshot->version);
            self::assertEquals(new MembershipPlacement($mode, $revision), $snapshot->picture->placement);
        }
    }

    /** Each fact replaces only itself, so a block outlives every other membership change. */
    public function testOtherMembershipChangesKeepThePlacementMode(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $start = new NodePlacementModeState(NodePlacementMode::Blocked, 3);
        $topic = new MembershipTopic($local, $start, static fn (): bool => true, static fn (): bool => false, null);
        $server = new PeerServer('127.0.0.1', 0, $local->toIdentity(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $neighbor = new PeerNodeSession($server, 'b', 'first', 'start', static function (): void {});
        $renamed = new PeerNodeEntry('a', 'Renamed', NodeRole::Master, [], null);
        $added = new PeerNodeEntry('b', 'B', NodeRole::Slave, [], null, 'start');
        foreach ([
            static fn () => $topic->recordLocal($renamed),
            static fn () => $topic->recordFirstHand($neighbor, $added),
            static fn () => $topic->publishLeadership(1, true),
            static fn () => $topic->publishLeaving('b'),
        ] as $index => $publish) {
            $publish();
            $snapshot = $topic->publisher->snapshot();
            self::assertSame($index + 2, $snapshot->version);
            self::assertEquals(new MembershipPlacement(NodePlacementMode::Blocked, 3), $snapshot->picture->placement);
        }

        $topic->publishPlacement(NodePlacementMode::Open, 4);
        $picture = $topic->publisher->snapshot()->picture;
        self::assertEquals([$renamed, $added], $picture->nodes);
        self::assertEquals(new MembershipLeadershipClaim(1, true), $picture->leadership);
        self::assertEquals(new MembershipLeaving('b'), $picture->leaving);
        self::assertEquals(new MembershipPlacement(NodePlacementMode::Open, 4), $picture->placement);
    }

    /** The state named by then opens the picture, and only another state moves it on. */
    public function testPublishesOnlyChangesOfItsBrowserEntrance(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $closed = static fn (): bool => false;
        $silent = new MembershipTopic($local, NodePlacementModeState::initial(), $closed, $closed, null);
        self::assertNull($silent->publisher->snapshot()->picture->browserEntrance);

        $topic = new MembershipTopic($local, NodePlacementModeState::initial(), $closed, $closed, null, BrowserEntranceState::Starting);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame(1, $snapshot->version);
        self::assertEquals(new MembershipBrowserEntrance(BrowserEntranceState::Starting), $snapshot->picture->browserEntrance);
        foreach ([
            [BrowserEntranceState::Starting, 1],
            [BrowserEntranceState::Open, 2],
            [BrowserEntranceState::Open, 2],
            [BrowserEntranceState::Leaving, 3],
            [BrowserEntranceState::Closed, 4],
            [BrowserEntranceState::Open, 5],
        ] as [$state, $version]) {
            $topic->publishBrowserEntrance($state);
            $snapshot = $topic->publisher->snapshot();
            self::assertSame($version, $snapshot->version);
            self::assertEquals(new MembershipBrowserEntrance($state), $snapshot->picture->browserEntrance);
        }
    }

    /** Each fact replaces only itself, in both directions. */
    public function testOtherMembershipChangesKeepTheBrowserEntrance(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $voting = PeerTestVoting::forRole('a');
        $topic = new MembershipTopic(
            $local, NodePlacementModeState::initial(), static fn (): bool => true, static fn (): bool => false,
            $voting, BrowserEntranceState::Leaving,
        );
        $entrance = new MembershipBrowserEntrance(BrowserEntranceState::Leaving);
        $initial = $topic->publisher->snapshot()->picture;
        self::assertEquals($voting, $initial->voting);
        self::assertEquals($entrance, $initial->browserEntrance);
        $server = new PeerServer('127.0.0.1', 0, $local->toIdentity(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $neighbor = new PeerNodeSession($server, 'b', 'first', 'start', static function (): void {});
        $renamed = new PeerNodeEntry('a', 'Renamed', NodeRole::Master, [], null);
        $added = new PeerNodeEntry('b', 'B', NodeRole::Slave, [], null, 'start');
        foreach ([
            static fn () => $topic->recordLocal($renamed),
            static fn () => $topic->recordFirstHand($neighbor, $added),
            static fn () => $topic->publishLeadership(1, true),
            static fn () => $topic->publishPlacement(NodePlacementMode::Blocked, 3),
            static fn () => $topic->publishLeaving('b'),
        ] as $index => $publish) {
            $publish();
            $snapshot = $topic->publisher->snapshot();
            self::assertSame($index + 2, $snapshot->version);
            self::assertEquals($voting, $snapshot->picture->voting);
            self::assertEquals($entrance, $snapshot->picture->browserEntrance);
        }

        $newVoting = MembershipVoting::fromLocal(PeerTestVoting::local('a', 1, 1), ['a']);
        $topic->publishVoting($newVoting);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame(7, $snapshot->version);
        self::assertEquals($newVoting, $snapshot->picture->voting);
        self::assertEquals($entrance, $snapshot->picture->browserEntrance);

        $topic->publishBrowserEntrance(BrowserEntranceState::Closed);
        $picture = $topic->publisher->snapshot()->picture;
        self::assertEquals([$renamed, $added], $picture->nodes);
        self::assertEquals(new MembershipLeadershipClaim(1, true), $picture->leadership);
        self::assertEquals(new MembershipLeaving('b'), $picture->leaving);
        self::assertEquals(new MembershipPlacement(NodePlacementMode::Blocked, 3), $picture->placement);
        self::assertEquals(new MembershipBrowserEntrance(BrowserEntranceState::Closed), $picture->browserEntrance);
        self::assertEquals($newVoting, $picture->voting);
    }

    /** A peer's copy can include a neighbor that has never described itself to the local publisher. */
    public function testOnlyTheCurrentSessionContributesItsOwnersEntryToTheLocalPicture(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $server = new PeerServer('127.0.0.1', 0, $local->toIdentity(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $first = new PeerNodeSession($server, 'b', 'first', 'start', static function (): void {});
        $current = $first;
        $topic = new MembershipTopic($local, NodePlacementModeState::initial(), static function (PeerNodeSession $source) use (&$current): bool {
            return $source === $current;
        }, static fn (): bool => false, null);
        $owner = new PeerNodeEntry('b', 'B', NodeRole::Slave, [], new PeerAddress('localhost', 9000));
        $neighbor = new PeerNodeEntry('c', 'C', NodeRole::Master, [], null, 'neighbor-start');
        $withoutStart = new PeerNodeEntry('d', 'D', NodeRole::Slave, [], null);
        $picture = new MembershipPicture([$owner, $neighbor, $withoutStart], null, null, PeerTestMembership::open(), null);
        $copy = $topic->copyFor($first);
        $copy->applySnapshot($first, new PeerTopicSnapshotDTO(PeerTopicName::Membership, 8, $picture));
        foreach ($picture->nodes as $entry) {
            $topic->recordFirstHand($first, $entry);
        }
        self::assertSame([$owner, $neighbor, $withoutStart], $copy->picture->nodes);
        self::assertEquals([$local, $owner->withStart('start')], $topic->publisher->snapshot()->picture->nodes);
        self::assertSame(2, $topic->publisher->snapshot()->version);
        self::assertSame('start', $topic->directStart('b'));
        self::assertNull($topic->directStart('c'));

        $copy->applyChange($first, PeerTestMembership::change(10, $neighbor));
        self::assertFalse($copy->fresh);
        self::assertSame('start', $topic->directStart('b'));
        $topic->markStale($first);
        $current = new PeerNodeSession($server, 'b', 'next', 'restart', static function (): void {});
        self::assertNull($topic->copyFor($first));
        self::assertSame($copy, $topic->copyFor($current));
        $copy->applySnapshot($current, new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, $picture));
        $topic->markStale($first);
        self::assertTrue($copy->fresh);
        $topic->recordFirstHand($current, $owner);
        self::assertSame(3, $topic->publisher->snapshot()->version);
        self::assertSame('restart', $topic->directStart('b'));

        $updated = new PeerNodeEntry('b', 'B', NodeRole::Slave, ['jobs'], $owner->address);
        $topic->recordFirstHand($current, $updated);
        $topic->recordFirstHand($first, $owner);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame(4, $snapshot->version);
        self::assertEquals([$local, $updated->withStart('restart')], $snapshot->picture->nodes);
    }
}
