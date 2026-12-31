<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer\Topic;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerNodeEntry;
use Hilos\Cluster\Peer\DTO\PeerRtClaimEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\FreezeApplied;
use Hilos\Cluster\Peer\Topic\FreezeBarrierRoster;
use Hilos\Cluster\Peer\Topic\FreezeChange;
use Hilos\Cluster\Peer\Topic\FreezeCircle;
use Hilos\Cluster\Peer\Topic\FreezeIntent;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeTarget;
use Hilos\Cluster\Peer\Topic\FreezeTopic;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\FreezeWindow;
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
use Hilos\Cluster\Placement\NodePlacementModeState;
use Hilos\Core\Daemon\SignalHoldIndex;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMarkers;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestMembership;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestTls;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionProperty;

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
        $picture = new MembershipPicture([], null, null, PeerTestMembership::open(), null);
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
            self::assertStringEndsWith('Peer membership from owner is missing a version before 5', $lines[0]);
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

    public function testConnectionsCopyAppliesRecordsByTheirExactKeys(): void
    {
        $topic = PeerTopicName::BrowserConnections;
        $copy = new PeerTopicCopy($topic, $this->owner->nodeId);
        $first = new ConnectionsOrder(1, 'recipient', 'start-b', ConnectionsOrderKind::Close, acceptKey: 'tab-a');
        $second = new ConnectionsOrder(
            2, 'recipient', 'start-b', ConnectionsOrderKind::LeaveGroups, acceptKey: 'tab-b', throughMembershipGeneration: 3,
        );
        $remove = new ConnectionsApplied('origin', 'old-start', 1);
        $keep = new ConnectionsApplied('origin', 'new-start', 1);
        $add = new ConnectionsApplied('other-origin', 'old-start', 1);
        $snapshot = new ConnectionsPicture(['open'], [$first], [$remove, $keep]);
        $copy->applySnapshot($this->owner, new PeerTopicSnapshotDTO($topic, 1, $snapshot));

        $change = new ConnectionsChange(
            ['new'], ['open'], putOrders: [$second], removeOrders: [1], putApplied: [$add], removeApplied: [$remove],
        );
        self::assertSame($change, $copy->applyChange($this->owner, new PeerTopicChangeDTO($topic, 2, $change)));
        self::assertSame($change, $copy->applyChange($this->owner, new PeerTopicChangeDTO($topic, 3, $change)));
        self::assertEquals(new ConnectionsPicture(['new'], [$second], [$keep, $add]), $copy->picture);
        self::assertSame([$first], $snapshot->orders);
        self::assertSame([$remove, $keep], $snapshot->applied);
    }

    /**
     * @param bool $snapshot Whether the producer reused the number in a picture
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnOrderNumberReusedByMistakeLeavesTheAcceptedPictureIntact(bool $snapshot): void
    {
        $topic = PeerTopicName::BrowserConnections;
        $copy = new PeerTopicCopy($topic, $this->owner->nodeId);
        $first = new ConnectionsOrder(1, 'recipient', 'start-b', ConnectionsOrderKind::Close, acceptKey: 'tab-a');
        $second = new ConnectionsOrder(1, 'recipient', 'start-b', ConnectionsOrderKind::Close, acceptKey: 'tab-b');
        $accepted = new ConnectionsPicture(['open'], [$first]);
        $copy->applySnapshot($this->owner, new PeerTopicSnapshotDTO($topic, 1, $accepted));

        $this->expectException(PeerTransportException::class);
        $this->expectExceptionMessage('Connections order 1 changed meaning');
        try {
            if ($snapshot) {
                $copy->applySnapshot($this->owner, new PeerTopicSnapshotDTO($topic, 2, new ConnectionsPicture(['new'], [$second])));
            } else {
                $change = new ConnectionsChange(['new'], ['open'], putOrders: [$second]);
                $copy->applyChange($this->owner, new PeerTopicChangeDTO($topic, 2, $change));
            }
        } finally {
            self::assertSame($accepted, $copy->picture);
            self::assertSame(1, $copy->version);
            self::assertTrue($copy->fresh);
        }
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
        $publisher = new PeerTopicPublisher(
            PeerTopicName::Membership, new MembershipPicture([], null, null, PeerTestMembership::open(), null), $send,
        );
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
        $publisher = new PeerTopicPublisher(
            PeerTopicName::Membership, new MembershipPicture([], null, null, PeerTestMembership::open(), null), $send,
        );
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

    public function testSynchronousSnapshotAdmissionKeepsTheSameSessionFromSubscribingTwice(): void
    {
        $versions = [];
        $send = function (PeerNodeSession $session, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame) use (&$publisher, &$versions): bool {
            $versions[] = $frame->version;
            if ($frame instanceof PeerTopicSnapshotDTO) {
                $publisher->subscribe($session);
            }
            return true;
        };
        $publisher = new PeerTopicPublisher(
            PeerTopicName::Membership, new MembershipPicture([], null, null, PeerTestMembership::open(), null), $send,
        );
        $publisher->subscribe($this->owner);
        $publisher->change(new MembershipChange(new MembershipLeadershipClaim(1, true)));

        self::assertSame([1, 2], $versions);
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
        $publisher = new PeerTopicPublisher(
            PeerTopicName::Membership, new MembershipPicture([], null, null, PeerTestMembership::open(), null), $send,
        );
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
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $topic = new MembershipTopic($local, NodePlacementModeState::initial(), static fn (): bool => true, $send, null);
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
        $local = new PeerNodeEntry('a', 'A', NodeRole::Master, [], null);
        $topic = new MembershipTopic($local, NodePlacementModeState::initial(), static fn (): bool => true, $send, null);
        $topic->subscribe($this->owner);
        $topic->subscribe($second);
        try {
            $topic->publishLeadership(1, true);
            self::fail('The change must surface the entropy failure');
        } catch (RandomException $raised) {
            self::assertSame($fatal, $raised);
        }
    }

    public function testFreezePublisherOrdersReentrantUpdatesAndSnapshotsTheCurrentBarrier(): void
    {
        $descriptor = new ProtectedModeQuiesceData('restore', 'backup', null, null, null, 'f1:issuer:2');
        $firstTarget = new FreezeTarget('activating', 'freeze', false, ['leader'], $descriptor, null);
        $nextTarget = new FreezeTarget('active', 'freeze', true, ['leader', 'follower'], $descriptor, null);
        $applied = new FreezeApplied('f1:issuer:2', 'active', true);
        $nextIntent = new FreezeIntent(5, $nextTarget, ['issuer' => 1], []);
        $frames = [];
        $late = $this->session('late', 'late');
        $topic = null;
        $topic = new FreezeTopic(static fn (): bool => true, function (
            PeerNodeSession $session,
            PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame,
        ) use (&$topic, &$frames, $applied, $late): bool {
            $frames[$session->nodeId][] = $frame;
            if ($session === $this->owner && $frame->version === 3) {
                $topic->publishApplied($applied);
                $topic->publisher->subscribe($late);
            }
            return true;
        });
        $topic->publisher->subscribe($this->owner);
        $topic->publishIntent(new FreezeIntent(5, $firstTarget, [], []));
        $topic->publishIntent($nextIntent);

        [$initial, $first, $next, $report] = $frames[$this->owner->nodeId];
        self::assertSame([1, 2, 3, 4], [$initial->version, $first->version, $next->version, $report->version]);
        self::assertEquals(new FreezePicture(null, null), $initial->picture);
        self::assertSame(['leader'], $first->change->value->target->barrierNodeIds);
        self::assertSame($nextIntent, $next->change->value);
        self::assertSame($applied, $report->change->value);
        self::assertCount(1, $frames[$late->nodeId]);
        self::assertSame(4, $frames[$late->nodeId][0]->version);
        self::assertEquals(new FreezePicture($nextIntent, $applied), $frames[$late->nodeId][0]->picture);
    }

    public function testFreezeDeliveryPaysForVersionsWhoseOriginalSessionEnded(): void
    {
        $index = new SignalHoldIndex();
        $index->add(1);
        $sessions = [1 => $this->owner];
        $examined = 0;
        $walk = static function (Generator $slots) use (&$sessions, &$examined): Generator {
            ++$examined;
            foreach ($slots as $slot) {
                yield $sessions[$slot] ?? null;
            }
        };
        $frames = [];
        $topic = new FreezeTopic(
            static fn (PeerNodeSession $held): bool => $held->session->endReason() === null,
            static function (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame) use (&$frames): bool {
                $frames[$held->id][] = $frame;
                return true;
            },
            static fn (): Generator => $walk($index->candidates()),
        );
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $topic->subscribe($this->owner);
            $descriptor = new ProtectedModeQuiesceData('restore', 'backup', null, null, null, 'f1:issuer:2');
            $hashes = [];
            $roster = FreezeBarrierRoster::fromNodes(['leader']);
            $intent = static fn (array $hashes): FreezeIntent => new FreezeIntent(5, new FreezeTarget(
                ProtectedModeRuntime::PHASE_VERIFYING,
                ProtectedModeRuntime::ENTRY_MODE_FREEZE,
                true,
                $roster,
                $descriptor,
                new FreezeWindow($hashes, [], null),
            ), []);
            for ($version = 1; $version <= 40; ++$version) {
                $hashes[] = hash('sha256', "code-{$version}");
                $topic->publishIntent($intent($version === 40 ? $hashes : []));
            }

            $this->owner->session->end(PeerSessionEndReason::Silence);
            $topic->unsubscribe($this->owner);
            $index->remove(1);
            unset($sessions[1]);
            $next = $this->session($this->owner->nodeId, 'next');
            $index->add(2);
            $sessions[2] = $next;
            $topic->subscribe($next);
            self::assertSame(41, $frames[$next->id][0]->version);
            self::assertSame($hashes, $frames[$next->id][0]->picture->intent->target->window->passHashes);
            self::assertSame(0, $examined);

            $atOtherOwner = null;
            $other = $loop->createReadyWork(static function () use (&$atOtherOwner, &$examined): void {
                $atOtherOwner = $examined;
            });
            $other->markReady();
            $loop->tick();
            self::assertSame(32, $atOtherOwner);
            self::assertSame(32, $examined);
            self::assertTrue($topic->hasDelivery());
            $loop->tick();
            self::assertSame(40, $examined);
            self::assertFalse($topic->hasDelivery());
            self::assertCount(1, $frames[$this->owner->id]);
            self::assertCount(1, $frames[$next->id]);

            $hashes[] = hash('sha256', 'next-code');
            $topic->publishIntent($intent($hashes));
            $loop->tick();
            self::assertCount(2, $frames[$next->id]);
            self::assertInstanceOf(PeerTopicChangeDTO::class, $frames[$next->id][1]);
            self::assertSame(42, $frames[$next->id][1]->version);
        } finally {
            $topic->retireDelivery();
            $loop->close();
        }
    }

    /** @param string $recipient Publication or copy path that releases the historical window */
    #[TestWith(['live'])]
    #[TestWith(['refused'])]
    #[TestWith(['empty'])]
    #[TestWith(['copy'])]
    #[TestWith(['ended copy'])]
    public function testHistoricalWindowRetiresAcrossNativePortions(string $recipient): void
    {
        $sent = [];
        $topic = new FreezeTopic(
            static fn (PeerNodeSession $held): bool => $held->session->endReason() === null,
            static function (PeerNodeSession $held, PeerTopicSnapshotDTO|PeerTopicChangeDTO $frame, string $json) use (&$sent, $recipient): bool {
                $sent[] = $json;
                return $recipient !== 'refused' || $frame instanceof PeerTopicSnapshotDTO;
            },
        );
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $hashes = array_map(static fn (int $pass): string => hash('sha256', "code-{$pass}"), range(1, 70));
            $descriptor = new ProtectedModeQuiesceData('restore', 'backup', null, null, null, 'f1:issuer:2');
            $first = new FreezeIntent(5, new FreezeTarget(
                ProtectedModeRuntime::PHASE_VERIFYING,
                ProtectedModeRuntime::ENTRY_MODE_FREEZE,
                true,
                ['leader'],
                $descriptor,
                new FreezeWindow($hashes, [], null),
            ), []);
            $release = $first->withRelease($descriptor->freezeId, null);
            if ($recipient === 'copy' || $recipient === 'ended copy') {
                $copy = $topic->copyFor($this->owner);
                $copy->applySnapshot($this->owner, new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture($first, null)));
                if ($recipient === 'ended copy') {
                    $successor = $this->session('successor', 'successor-session');
                    $topic->copyFor($successor)->applySnapshot($successor, new PeerTopicSnapshotDTO(
                        PeerTopicName::Freeze, 1, new FreezePicture($release, null),
                    ));
                    $topic->markStale($this->owner);
                    self::assertNull($topic->freshPictureFor($this->owner));
                    self::assertNull($copy->picture?->intent);
                    self::assertSame($release, $topic->freshPictureFor($successor)->intent);
                } else {
                    $copy->applyChange($this->owner, new PeerTopicChangeDTO(
                        PeerTopicName::Freeze, 2, new FreezeChange(FreezeChange::KIND_INTENT, $release),
                    ));
                    self::assertSame($release, $topic->freshPictureFor($this->owner)->intent);
                }
            } else {
                if ($recipient !== 'empty') {
                    $topic->subscribe($this->owner);
                }
                $topic->publishIntent($first);
                $topic->publishIntent($release);
                self::assertSame($release, $topic->publisher->snapshot()->picture->intent);
            }
            unset($first);

            $readyAtOtherOwner = null;
            $loop->createReadyWork(static function () use ($topic, &$readyAtOtherOwner): void {
                $readyAtOtherOwner = $topic->hasDelivery();
            })->markReady();
            $loop->tick();
            self::assertTrue($readyAtOtherOwner);
            // Pay for the pass list and membership index, their cursor start, and two steps for the one-member roster.
            // The publisher can spend one initial step, two recipient visits and two version completions.
            self::assertRetirementFinishesAcrossNativePortions($loop, $topic, 2 * count($hashes) + 1 + 2 + 5);
            self::assertCount(match ($recipient) { 'live' => 3, 'refused' => 2, default => 0 }, $sent);
            if ($sent !== []) {
                self::assertStringContainsString($hashes[69], $sent[1]);
            }
        } finally {
            $topic->retireDelivery();
            $loop->close();
        }
    }

    #[TestWith([false], 'incoming change')]
    #[TestWith([true], 'synchronous publication')]
    public function testRetirementWaitsForTheReplacementLoop(bool $publish): void
    {
        $topic = new FreezeTopic(static fn (): bool => true, static fn (): bool => true);
        $oldLoop = new EventLoop();
        $newLoop = new EventLoop();
        $topic->bindDeliveryLoop($oldLoop);
        try {
            $first = new FreezeIntent(5, null, array_fill_keys(
                array_map(static fn (int $number): string => "issuer-{$number}", range(1, 70)),
                1,
            ));
            $next = new FreezeIntent(5, null, ['issuer-70' => 2]);
            $copy = $topic->copyFor($this->owner);
            if ($publish) {
                $topic->publishIntent($first);
                $oldLoop->tick();
            } else {
                $copy->applySnapshot($this->owner, new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture($first, null)));
            }
            unset($first);
            $topic->bindDeliveryLoop(null);
            if ($publish) {
                $topic->publishIntent($next);
                self::assertSame($next, $topic->publisher->snapshot()->picture->intent);
            } else {
                $copy->applyChange($this->owner, new PeerTopicChangeDTO(
                    PeerTopicName::Freeze, 2, new FreezeChange(FreezeChange::KIND_INTENT, $next),
                ));
                self::assertSame($copy, $topic->copyFor($this->owner));
                self::assertSame($next, $topic->freshPictureFor($this->owner)->intent);
            }
            self::assertFalse($oldLoop->hasReadyWork());
            self::assertFalse($topic->hasDelivery());

            $topic->bindDeliveryLoop($newLoop);
            self::assertTrue($topic->hasDelivery());
            $work = new ReflectionProperty(FreezeTopic::class, 'retirements')->getValue($topic);
            $retirement = $work->bottom();
            $seen = null;
            $newLoop->createReadyWork(static function () use (&$seen, $retirement): void {
                $seen = $retirement->key();
            })->markReady();
            $newLoop->tick();
            self::assertSame(32, $seen);
            $newLoop->tick();
            self::assertSame(64, $retirement->key());
            $newLoop->tick();
            self::assertFalse($retirement->valid());
            self::assertFalse($topic->hasDelivery());
        } finally {
            $topic->retireDelivery();
            $oldLoop->close();
            $newLoop->close();
        }
    }

    /** Long rights exhaust the byte limit before the step limit and leave the coordinator its share. */
    public function testRetirementSharesDispatchBytesWithWindowReduction(): void
    {
        $topic = new FreezeTopic(static fn (): bool => true, static fn (): bool => true, hasSyncDemand: static fn (): bool => true);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $hashes = array_map(static fn (string $letter): string => str_repeat($letter, 4096), range('a', 'i'));
            $circle = new FreezeCircle(count($hashes), $hashes);
            unset($hashes);
            $retirement = $topic->queueRetirement(...);
            FreezePayloadRetirement::bind($circle, $retirement);
            unset($circle);

            $loop->tick();
            $budget = $topic->syncBudget();
            self::assertNotNull($budget);
            self::assertTrue($topic->hasDelivery());
            self::assertSame(8192, $budget->takeExact(8192));
            self::assertNull($budget->takeExact());
            self::assertSame($budget, $topic->syncBudget());

            $loop->tick();
            // Both the photographed hashes and their membership keys consume the peer share.
            self::assertTrue($topic->hasDelivery());
            self::assertNotSame($budget, $topic->syncBudget());
            $loop->tick();
            self::assertFalse($topic->hasDelivery());
        } finally {
            $topic->retireDelivery();
            $loop->close();
        }
    }

    #[TestWith([false], 'first owner retires')]
    #[TestWith([true], 'first owner remains synchronous')]
    public function testRetirementFallsBackToTheNativeTopic(bool $firstStaysSynchronous): void
    {
        $firstTopic = new FreezeTopic(static fn (): bool => true, static fn (): bool => true);
        $remainingTopic = new FreezeTopic(static fn (): bool => true, static fn (): bool => true);
        $loop = new EventLoop();
        $remainingTopic->bindDeliveryLoop($loop);
        try {
            $intent = new FreezeIntent(5, null, array_fill_keys(
                array_map(static fn (int $number): string => "issuer-{$number}", range(1, 70)),
                1,
            ));
            $firstTopic->publishIntent($intent);
            $remainingTopic->publishIntent($intent);
            $loop->tick();
            if ($firstStaysSynchronous) {
                $firstTopic->publishIntent(null);
            } else {
                $firstTopic->retireDelivery();
                unset($firstTopic);
            }
            unset($intent);

            $remainingTopic->publishIntent(null);
            $loop->tick();
            self::assertNull($remainingTopic->publisher->snapshot()->picture->intent);
            self::assertTrue($remainingTopic->hasDelivery());
            $loop->tick();
            self::assertTrue($remainingTopic->hasDelivery());
            $loop->tick();
            self::assertFalse($remainingTopic->hasDelivery());
        } finally {
            $remainingTopic->retireDelivery();
            $loop->close();
        }
    }

    public function testFreezeCopyExposesFactsOnlyFromItsExactCurrentSession(): void
    {
        $first = $this->owner;
        $current = $first;
        $topic = new FreezeTopic(static function (PeerNodeSession $session) use (&$current): bool {
            return $session === $current;
        }, static fn (): bool => false);
        $intent = new FreezeIntent(4, null, ['issuer' => 2], []);
        $picture = new FreezePicture($intent, null);
        $copy = $topic->copyFor($first);
        $copy->applySnapshot($first, new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 3, $picture));
        self::assertSame($picture, $topic->freshPictureFor($first));

        $current = $this->session($first->nodeId, 'replacement');
        self::assertNull($topic->copyFor($first));
        self::assertNull($topic->freshPictureFor($current));
        self::assertSame($copy, $topic->copyFor($current));
        $copy->applySnapshot($current, new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, $picture));
        $topic->markStale($first);

        $applied = new FreezeApplied('f1:issuer:2', 'inactive', false);
        $change = new FreezeChange('applied', $applied);
        $next = new PeerTopicChangeDTO(PeerTopicName::Freeze, 2, $change);
        self::assertNull($copy->applyChange($first, $next));
        self::assertSame($change, $copy->applyChange($current, $next));
        self::assertNull($copy->applyChange($current, $next));
        self::assertSame($intent, $topic->freshPictureFor($current)?->intent);
        self::assertSame($applied, $topic->freshPictureFor($current)?->applied);
        self::assertNull($copy->applyChange($current, new PeerTopicChangeDTO(PeerTopicName::Freeze, 4, $change)));
        self::assertNull($topic->freshPictureFor($current));
        self::assertSame(2, $copy->version);
        self::assertSame($applied, $copy->picture->applied);
    }

    /** A cleared local window and a stale peer copy both retire their admission list and pair index. */
    public function testFreezeWindowLocalInputAndStaleCopyRetireTheirStorageInPortions(): void
    {
        $held = $this->owner;
        $topic = new FreezeTopic(static fn (PeerNodeSession $session): bool => $session === $held, static fn (): bool => true);
        $loop = new EventLoop();
        $topic->bindDeliveryLoop($loop);
        try {
            $admissions = array_map(
                static fn (int $number): FreezeWindowAdmission => new FreezeWindowAdmission('pass', "session-{$number}"),
                range(1, 70),
            );
            // Each admission has a list entry and an index leaf. The index has one shared pass key and each cursor starts once.
            $retirementSteps = 2 * count($admissions) + 1 + 2;
            $generation = 'f1:issuer:1';
            $topic->retainLocalWindowInput(new FreezeWindowInput($generation, null, $admissions));
            self::assertSame($generation, $topic->localWindowInput()->freezeId);
            $topic->retainLocalWindowInput(null);
            self::assertNull($topic->localWindowInput());
            $loop->tick();
            // The publisher starts once and completes two versions with no subscribers.
            self::assertRetirementFinishesAcrossNativePortions($loop, $topic, $retirementSteps + 3);

            $copy = $topic->copyFor($held);
            $input = new FreezeWindowInput($generation, null, $admissions);
            $copy->applySnapshot($held, new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 3, new FreezePicture(null, null, $input)));
            $applied = new FreezeChange(FreezeChange::KIND_APPLIED, new FreezeApplied($generation, ProtectedModeRuntime::PHASE_ACTIVE, true));
            $change = new PeerTopicChangeDTO(PeerTopicName::Freeze, 4, $applied);
            self::assertSame($change->change, $copy->applyChange($held, $change));
            self::assertNull($copy->applyChange($held, $change));
            self::assertSame($input, $topic->freshPictureFor($held)->windowInput);
            unset($input, $change);
            $gap = new PeerTopicChangeDTO(PeerTopicName::Freeze, 6, $applied);
            self::assertNull($copy->applyChange($held, $gap));
            self::assertNull($topic->freshPictureFor($held));
            self::assertNull($copy->picture->windowInput);
            $loop->tick();
            self::assertRetirementFinishesAcrossNativePortions($loop, $topic, $retirementSteps);
        } finally {
            $topic->retireDelivery();
            $loop->close();
        }
    }

    /**
     * Checks the pending work after the first dispatch and bounds the rest of the retirement.
     *
     * @param EventLoop $loop Native loop that dispatches the topic owner
     * @param FreezeTopic $topic Owner of the retired storage
     * @param int $steps Upper bound for the fixture's entries, cursor starts and publisher visits
     */
    private static function assertRetirementFinishesAcrossNativePortions(EventLoop $loop, FreezeTopic $topic, int $steps): void
    {
        self::assertTrue($topic->hasDelivery(), 'Expected retirement work after dispatch 1');
        for ($portion = 2; $portion <= 3; ++$portion) {
            $loop->tick();
            self::assertTrue($topic->hasDelivery(), "Expected retirement work after dispatch {$portion}");
        }

        // The short keys and values in these fixtures fit the byte allowance for a full dispatch of steps.
        $maxPortions = (int)ceil($steps / FreezeDispatchBudget::STEPS);
        for ($portion = 3; $portion < $maxPortions && $topic->hasDelivery(); ++$portion) {
            $loop->tick();
        }
        self::assertFalse($topic->hasDelivery(), "Retirement exceeded {$maxPortions} dispatches");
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
            new MembershipPicture([], new MembershipLeadershipClaim(0, false), null, PeerTestMembership::open(), null),
        );
    }

    private function change(int $version, PeerNodeEntry|MembershipLeadershipClaim|MembershipLeaving $value): PeerTopicChangeDTO
    {
        return new PeerTopicChangeDTO(PeerTopicName::Membership, $version, new MembershipChange($value));
    }
}
