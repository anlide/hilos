<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer\Topic;

use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use PHPUnit\Framework\TestCase;

final class MembershipTopicTest extends TestCase
{
    /** A quorum-only epoch leaves the publisher on its current version. */
    public function testMasterPublishesOnlyChangesOfItsLeadershipPair(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $topic = new MembershipTopic($local, static fn (): bool => false, static fn (): bool => false);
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
        $local = new PeerNodeEntry('a', 'A', NodeRole::Slave, [], null);
        $topic = new MembershipTopic($local, static fn (): bool => false, static fn (): bool => false);
        $topic->recordLocal($local);
        self::assertSame(1, $topic->publisher->snapshot()->version);

        $renamed = new PeerNodeEntry('a', 'Renamed', NodeRole::Slave, [], null);
        $topic->recordLocal($renamed);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame(2, $snapshot->version);
        self::assertSame([$renamed], $snapshot->picture->nodes);
        self::assertNull($snapshot->picture->leadership);
    }

    /** A peer's copy can include a neighbor that has never described itself to the local publisher. */
    public function testOnlyTheCurrentSessionContributesItsOwnersEntryToTheLocalPicture(): void
    {
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $server = new PeerServer('127.0.0.1', 0, $local->toIdentity(), [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $first = new PeerNodeSession($server, 'b', 'first', 'start', static function (): void {});
        $current = $first;
        $topic = new MembershipTopic($local, static function (PeerNodeSession $source) use (&$current): bool {
            return $source === $current;
        }, static fn (): bool => false);
        $owner = new PeerNodeEntry('b', 'B', NodeRole::Slave, [], new PeerAddress('localhost', 9000));
        $neighbor = new PeerNodeEntry('c', 'C', NodeRole::Master, [], null);
        $picture = new MembershipPicture([$owner, $neighbor], null, null);
        $copy = $topic->copyFor($first);
        $copy->applySnapshot($first, new PeerTopicSnapshotDTO(PeerTopicName::Membership, 8, $picture));
        foreach ($picture->nodes as $entry) {
            $topic->recordFirstHand($first, $entry);
        }
        self::assertSame([$owner, $neighbor], $copy->picture->nodes);
        self::assertSame([$local, $owner], $topic->publisher->snapshot()->picture->nodes);
        self::assertSame(2, $topic->publisher->snapshot()->version);

        $topic->markStale($first);
        self::assertFalse($copy->fresh);
        $current = new PeerNodeSession($server, 'b', 'next', 'restart', static function (): void {});
        self::assertNull($topic->copyFor($first));
        self::assertSame($copy, $topic->copyFor($current));
        $copy->applySnapshot($current, new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, $picture));
        $topic->markStale($first);
        self::assertTrue($copy->fresh);
        $topic->recordFirstHand($current, new PeerNodeEntry('b', 'B', NodeRole::Slave, [], new PeerAddress('localhost', 9000)));
        self::assertSame(2, $topic->publisher->snapshot()->version);

        $updated = new PeerNodeEntry('b', 'B', NodeRole::Slave, ['jobs'], $owner->address);
        $topic->recordFirstHand($current, $updated);
        $topic->recordFirstHand($first, $owner);
        $snapshot = $topic->publisher->snapshot();
        self::assertSame(3, $snapshot->version);
        self::assertSame([$local, $updated], $snapshot->picture->nodes);
    }
}
