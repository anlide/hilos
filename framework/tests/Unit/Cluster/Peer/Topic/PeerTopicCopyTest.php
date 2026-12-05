<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipLeadershipClaim;
use Hilos\Cluster\Peer\Topic\MembershipLeaving;
use Hilos\Cluster\Peer\Topic\MembershipPicture;
use Hilos\Cluster\Peer\Topic\MembershipTopic;
use Hilos\Cluster\Peer\Topic\PeerTopicCopy;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PeerTopicPublisher;
use Hilos\Cluster\Peer\Topic\RtClaimsChange;
use Hilos\Cluster\Peer\Topic\RtClaimsPicture;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;

/** Topic publication and receipt on exact session objects, without a writer or a connection. */
final class PeerTopicCopyTest extends TestCase
{
    private PeerServer $server;
    private PeerNodeSession $owner;
    private PeerTopicCopy $copy;

    protected function setUp(): void
    {
        $local = NodeIdentity::of('local', 'Local', NodeRole::Master, []);
        $this->server = new PeerServer('127.0.0.1', 0, $local, [], PeerTestTls::unread(), PeerTestMarkers::shared());
        $this->owner = $this->session('owner', 'first');
        $this->copy = new PeerTopicCopy(PeerTopicName::Membership, $this->owner->nodeId);
    }

    public function testLowerSnapshotFromTheNextSessionReplacesTheEntireCopy(): void
    {
        $this->copy->applySnapshot($this->owner, $this->snapshot(14));
        $new = $this->session('owner', 'next');
        $picture = new MembershipPicture([], null, null);
        $this->copy->applySnapshot($new, new PeerTopicSnapshotDTO(PeerTopicName::Membership, 1, $picture));

        $this->copy->markStale($this->owner);
        self::assertNull($this->copy->applyChange($this->owner, $this->change(2, new MembershipLeaving(null))));
        self::assertSame($picture, $this->copy->picture);
        self::assertTrue($this->copy->fresh);
        self::assertSame(1, $this->copy->version);

        $change = $this->change(2, new MembershipLeadershipClaim(1, true));
        self::assertSame($change->change, $this->copy->applyChange($new, $change));
    }

    public function testConsecutiveChangesReplaceOnlyTheirFactAndDuplicatesHaveNoEffect(): void
    {
        $snapshot = $this->snapshot(8);
        $this->copy->applySnapshot($this->owner, $snapshot);
        $first = new PeerNodeEntry('b', 'Bee', NodeRole::Slave, [], null);
        $other = new PeerNodeEntry('c', 'See', NodeRole::Master, [], null);
        $updated = new PeerNodeEntry('b', 'Bee again', NodeRole::Slave, [], null);
        $leadership = new MembershipLeadershipClaim(4, true);
        $leaving = new MembershipLeaving('c');
        foreach ([$first, $other, $updated, $leadership, $leaving] as $index => $fact) {
            $change = $this->change(9 + $index, $fact);
            self::assertSame($change->change, $this->copy->applyChange($this->owner, $change));
            self::assertSame($change->version, $this->copy->version);
        }

        $picture = $this->copy->picture;
        self::assertSame([$updated, $other], $picture->nodes);
        self::assertSame($leadership, $picture->leadership);
        self::assertSame($leaving, $picture->leaving);
        self::assertSame([], $snapshot->picture->nodes);
        self::assertNull($this->copy->applyChange($this->owner, $this->change(13, $first)));
        self::assertNull($this->copy->applyChange($this->owner, $this->change(9, $first)));
        self::assertSame($picture, $this->copy->picture);
        self::assertSame(13, $this->copy->version);
        self::assertTrue($this->copy->fresh);
    }

    public function testGapWarnsOnceAndKeepsTheLastCompletePictureUntilASnapshot(): void
    {
        $snapshot = $this->snapshot(3);
        $this->copy->applySnapshot($this->owner, $snapshot);
        $log = tempnam(sys_get_temp_dir(), 'topic-copy');
        self::assertIsString($log);
        Logger::setLogFile($log);
        try {
            $leaving = new MembershipLeaving(null);
            self::assertNull($this->copy->applyChange($this->owner, $this->change(3, $leaving)));
            self::assertSame('', file_get_contents($log));
            self::assertNull($this->copy->applyChange($this->owner, $this->change(5, $leaving)));
            self::assertNull($this->copy->applyChange($this->owner, $this->change(4, $leaving)));
            self::assertNull($this->copy->applyChange($this->owner, $this->change(6, $leaving)));
            self::assertFalse($this->copy->fresh);
            self::assertSame(3, $this->copy->version);
            self::assertSame($snapshot->picture, $this->copy->picture);
            $lines = file($log, FILE_IGNORE_NEW_LINES);
            self::assertCount(1, $lines);
            self::assertStringContainsString('WARNING', $lines[0]);
            self::assertStringEndsWith('Peer topic membership from owner: version 5 after 3, copy is stale until the next session', $lines[0]);
        } finally {
            Logger::resetLogFile();
            unlink($log);
        }
        $this->copy->applySnapshot($this->session('owner', 'next'), $this->snapshot(1));
        self::assertTrue($this->copy->fresh);
        self::assertSame(1, $this->copy->version);
    }

    public function testEndingTheBoundSessionRetainsItsPictureAndStopsChanges(): void
    {
        $snapshot = $this->snapshot(4);
        $this->copy->applySnapshot($this->owner, $snapshot);
        $this->copy->markStale($this->owner);
        self::assertNull($this->copy->applyChange($this->owner, $this->change(5, new MembershipLeaving(null))));
        self::assertFalse($this->copy->fresh);
        self::assertSame(4, $this->copy->version);
        self::assertSame($snapshot->picture, $this->copy->picture);
    }

    public function testConnectionsGapKeepsTheLastCompletePictureUntilTheNextSession(): void
    {
        $topic = PeerTopicName::BrowserConnections;
        $copy = new PeerTopicCopy($topic, $this->owner->nodeId);
        $copy->applySnapshot($this->owner, new PeerTopicSnapshotDTO($topic, 3, new ConnectionsPicture(['tab-a', 'tab-b'])));
        $change = new ConnectionsChange(['tab-c'], ['tab-a']);
        $frame = new PeerTopicChangeDTO($topic, 4, $change);
        self::assertSame($change, $copy->applyChange($this->owner, $frame));
        self::assertEquals(new ConnectionsPicture(['tab-b', 'tab-c']), $copy->picture);
        self::assertNull($copy->applyChange($this->owner, $frame));
        self::assertTrue($copy->fresh);

        $lastComplete = $copy->picture;
        $close = new ConnectionsChange([], ['tab-b']);
        self::assertNull($copy->applyChange($this->owner, new PeerTopicChangeDTO($topic, 6, $close)));
        self::assertNull($copy->applyChange($this->owner, new PeerTopicChangeDTO($topic, 5, $close)));
        self::assertFalse($copy->fresh);
        self::assertSame(4, $copy->version);
        self::assertSame($lastComplete, $copy->picture);

        $next = $this->session('owner', 'next');
        $picture = new ConnectionsPicture(['tab-d']);
        $copy->applySnapshot($next, new PeerTopicSnapshotDTO($topic, 1, $picture));
        $copy->markStale($this->owner);
        self::assertTrue($copy->fresh);
        self::assertSame(1, $copy->version);
        self::assertSame($picture, $copy->picture);
    }

    public function testEndedClaimsCopyWaitsForANewSessionBeforeUsingChanges(): void
    {
        $topic = PeerTopicName::RtClaims;
        $copy = new PeerTopicCopy($topic, $this->owner->nodeId);
        $claim = new PeerRtClaimEntry('owner', 'owner', null, ['rows']);
        $picture = new RtClaimsPicture([$claim]);
        $copy->applySnapshot($this->owner, new PeerTopicSnapshotDTO($topic, 1, $picture));
        $copy->markStale($this->owner);

        $clear = new RtClaimsChange([]);
        $frame = new PeerTopicChangeDTO($topic, 2, $clear);
        self::assertNull($copy->applyChange($this->owner, $frame));
        self::assertFalse($copy->fresh);
        self::assertSame($picture, $copy->picture);

        $next = $this->session('owner', 'next');
        $copy->applySnapshot($next, new PeerTopicSnapshotDTO($topic, 1, $picture));
        self::assertTrue($copy->fresh);
        self::assertNull($copy->applyChange($this->owner, $frame));
        self::assertSame($clear, $copy->applyChange($next, $frame));
        self::assertEquals(new RtClaimsPicture([]), $copy->picture);
        self::assertSame(2, $copy->version);
    }

    public function testNestedPublicationReachesEverySessionAfterTheCurrentVersion(): void
    {
        $first = $this->session('b', 'first');
        $second = $this->session('c', 'second');
        $deliveries = [];
        $send = static function (
            PeerNodeSession $session,
            PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame,
        ) use (&$publisher, &$deliveries, $first): bool {
            $deliveries[] = [$session->id, $frame->version];
            if ($session === $first && $frame->version === 2) {
                $nested = $publisher->change(new MembershipChange(new MembershipLeadershipClaim(1, false)));
                self::assertSame(3, $nested->version);
            }
            return true;
        };
        $publisher = new PeerTopicPublisher(PeerTopicName::Membership, new MembershipPicture([], null, null), $send);
        $publisher->subscribe($first);
        $publisher->subscribe($second);
        $frame = $publisher->change(new MembershipChange(new MembershipLeadershipClaim(1, true)));

        self::assertSame(2, $frame->version);
        self::assertSame([
            ['first', 1], ['second', 1], ['first', 2], ['second', 2], ['first', 3], ['second', 3],
        ], $deliveries);
        self::assertFalse($publisher->snapshot()->picture->leadership->leads);
    }

    public function testSnapshotCoversPendingVersionsAndReceivesEveryLaterChange(): void
    {
        $late = $this->session('late', 'late');
        $frames = [];
        $send = static function (PeerNodeSession $session, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame) use (&$publisher, &$frames, $late): bool {
            if ($session === $late) {
                $frames[] = $frame;
                if ($frame instanceof PeerTopicSnapshotDTO) {
                    $publisher->change(new MembershipChange(new MembershipLeaving(null)));
                }
            } elseif ($frame->version === 2) {
                $publisher->change(new MembershipChange(new MembershipLeadershipClaim(3, false)));
                $publisher->subscribe($late);
            }
            return true;
        };
        $publisher = new PeerTopicPublisher(PeerTopicName::Membership, new MembershipPicture([], null, null), $send);
        $publisher->subscribe($this->owner);
        $publisher->change(new MembershipChange(new MembershipLeadershipClaim(2, true)));
        $publisher->change(new MembershipChange(new MembershipLeadershipClaim(4, true)));

        self::assertCount(3, $frames);
        [$snapshot, $leaving, $leadership] = $frames;
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $snapshot);
        self::assertSame(3, $snapshot->version);
        self::assertEquals(new MembershipLeadershipClaim(3, false), $snapshot->picture->leadership);
        self::assertNull($snapshot->picture->leaving);
        $this->copy->applySnapshot($this->owner, $snapshot);
        self::assertSame(4, $leaving->version);
        self::assertSame($leaving->change, $this->copy->applyChange($this->owner, $leaving));
        self::assertSame(5, $leadership->version);
        self::assertSame($leadership->change, $this->copy->applyChange($this->owner, $leadership));
        self::assertEquals($publisher->snapshot()->picture, $this->copy->picture);
    }

    public function testSnapshotAdmissionCanPublishAChangeOrLoseItsExactSession(): void
    {
        $next = $this->session('owner', 'next');
        $versions = [];
        $send = function (PeerNodeSession $session, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame) use (&$publisher, &$versions): bool {
            $versions[] = [$session->id, $frame->version];
            if ($frame instanceof PeerTopicSnapshotDTO) {
                $publisher->change(new MembershipChange(new MembershipLeadershipClaim(1, true)));
            }
            return $session !== $this->owner;
        };
        $publisher = new PeerTopicPublisher(PeerTopicName::Membership, new MembershipPicture([], null, null), $send);
        $publisher->subscribe($this->owner);
        $publisher->subscribe($next);
        $publisher->unsubscribe($this->owner);
        $publisher->change(new MembershipChange(new MembershipLeaving(null)));
        $publisher->unsubscribe($next);
        $publisher->change(new MembershipChange(new MembershipLeaving('b')));
        self::assertSame([['first', 1], ['next', 2], ['next', 3], ['next', 4]], $versions);
    }

    /** @param bool $snapshotFails Whether the entropy source fails on the snapshot or its queued change */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testSnapshotAndDeferredChangePreserveTheEntropyFailure(bool $snapshotFails): void
    {
        $late = $this->session('late', 'late');
        $fatal = new RandomException('Entropy unavailable');
        $ordinary = new PeerTransportException('Writer unavailable');
        $versions = [];
        $send = static function (PeerNodeSession $session, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame) use (
            &$topic, $late, $fatal, $ordinary, $snapshotFails, &$versions,
        ): bool {
            $versions[] = [$session->id, $frame->version];
            if ($session === $late) {
                $topic->publishLeadership(1, true);
                throw $snapshotFails ? $fatal : $ordinary;
            }
            if ($frame instanceof PeerTopicChangeDTO) {
                throw $snapshotFails ? $ordinary : $fatal;
            }
            return true;
        };
        $topic = new MembershipTopic(new PeerNodeEntry('a', 'A', NodeRole::Master, [], null), static fn (): bool => true, $send);
        $topic->subscribe($this->owner);
        try {
            $topic->subscribe($late);
            self::fail('The snapshot admission must surface the entropy failure');
        } catch (RandomException $raised) {
            self::assertSame($fatal, $raised);
        }
        self::assertSame([['first', 1], ['late', 1], ['first', 2]], $versions);
    }

    public function testChangePreservesALaterRecipientsEntropyFailure(): void
    {
        $second = $this->session('second', 'second');
        $fatal = new RandomException('Entropy unavailable');
        $send = static function (PeerNodeSession $session, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame) use ($second, $fatal): bool {
            if ($frame instanceof PeerTopicChangeDTO) {
                throw $session === $second ? $fatal : new PeerTransportException('Writer unavailable');
            }
            return true;
        };
        $topic = new MembershipTopic(new PeerNodeEntry('a', 'A', NodeRole::Master, [], null), static fn (): bool => true, $send);
        $topic->subscribe($this->owner);
        $topic->subscribe($second);
        try {
            $topic->publishLeadership(1, true);
            self::fail('The change must surface the entropy failure');
        } catch (RandomException $raised) {
            self::assertSame($fatal, $raised);
        }
    }

    private function session(string $nodeId, string $id): PeerNodeSession
    {
        return new PeerNodeSession($this->server, $nodeId, $id, 'start', static function (): void {});
    }

    private function snapshot(int $version): PeerTopicSnapshotDTO
    {
        return new PeerTopicSnapshotDTO(
            PeerTopicName::Membership,
            $version,
            new MembershipPicture([], new MembershipLeadershipClaim(0, false), null),
        );
    }

    private function change(int $version, PeerNodeEntry|MembershipLeadershipClaim|MembershipLeaving $value): PeerTopicChangeDTO
    {
        return new PeerTopicChangeDTO(PeerTopicName::Membership, $version, new MembershipChange($value));
    }
}
