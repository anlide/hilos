<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Closure;
use Generator;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeConfirmDTO;
use Hilos\Cluster\Peer\DTO\PeerResumeDecisionDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupRequest;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPageRelease;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\FreezeWindowAdmission;
use Hilos\Cluster\Peer\Topic\FreezeWindowInput;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\SubscriptionRegistry;
use Hilos\Core\Sync\DTO\RtSyncDeletedSignalData;
use Hilos\Hilos;
use Hilos\ProtectedMode\FreezeReassessmentDecision;
use Hilos\ProtectedMode\FreezeWindowReassessment;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\DeliveryClass;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SplQueue;

/** The browser routing index under a fresh handshake, a writer cut and the end of a session. */
final class PeerConnectionsTopicTest extends TestCase
{
    private ScriptedPeerNetwork $network;
    private ClusterClientLocation $local;
    private ClusterClientLocation $remote;

    protected function setUp(): void
    {
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode('a');
        $this->network->addNode('b');
        $this->local = $this->registerIndex('a');
        $this->remote = $this->registerIndex('b');
    }

    protected function tearDown(): void
    {
        $this->network->close();
    }

    /** @param list<string> $keys Announced keys before any session exists */
    #[TestWith([[], 1])]
    #[TestWith([['0', 'kept'], 3])]
    public function testTheFirstPictureFollowsMembershipAndIncludesTheWholeAnnouncedSet(array $keys, int $version): void
    {
        if ($keys !== []) {
            $this->announce(['old']);
            $this->announce($keys);
        }
        $this->local->attachLocal('pending');

        $pipe = $this->network->link('a', 'b');
        $this->network->run();

        $frames = array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerFreezePartDTO
                || ($frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Membership)));
        self::assertCount(5, $frames);
        self::assertInstanceOf(PeerFreezePartDTO::class, $frames[1]);
        self::assertSame(0, $frames[1]->part);
        $frames[1] = PeerFreezeWireFixture::publication($frames[1], $frames[1]->bytes());
        self::assertSame(
            [PeerTopicName::Membership, PeerTopicName::Freeze, PeerTopicName::Membership,
                PeerTopicName::BrowserConnections, PeerTopicName::SourceInterest],
            array_column($frames, 'topic'),
        );
        self::assertSame($this->network->server('a')->localStart(), $frames[0]->picture->nodes[0]->start);
        self::assertEquals(new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, $version, new ConnectionsPicture($keys)), $frames[3]);
        $delivery = $frames[3]->frameDelivery();
        self::assertSame(DeliveryClass::State, $delivery->deliveryClass);
        self::assertSame(PeerLane::Control, $delivery->lane);
        self::assertFalse($delivery->carriesAfter());
        self::assertNull($this->remote->nodeFor('old'));
        self::assertNull($this->remote->nodeFor('pending'));
        foreach ($keys as $key) {
            self::assertSame('a', $this->remote->nodeFor($key));
        }
    }

    public function testTheFirstPictureProvidesTheReturnRouteForARecoveredSubscription(): void
    {
        $acceptKey = 'archive-tab';
        $page = HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE;
        $this->announce(['open-tab', $acceptKey]);

        $subscription = new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page), new WebSocketPageSubscribeSignalDTO($acceptKey, $page),
        );
        $response = new SignalDTO(
            new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_CHANGE_LOG), new SignalType(SignalTypeConstants::PAGE_RESPONSE),
            new SignalName($page), new PageResponseSignalData($page, new PagePayload()),
        );
        $origin = $this->network->server('a');
        $browser = $this->createMock(ClientSignalSink::class);
        $browser->expects(self::once())->method('recoverPeerPageHandoffs')->willReturnCallback(
            static function (string $nodeId) use ($origin, $subscription): void {
                self::assertTrue($origin->sendSignalToNode($nodeId, HilosAgentType::HILOS_CHANGE_LOG, null, $subscription));
            },
        );
        $browser->expects(self::once())->method('deliverSignalToClient')->with($acceptKey, $response, null);
        $this->network->within('a', static fn () => Hilos::$cluster->registerClientSignalSink($browser));

        $serving = $this->network->server('b');
        $agent = $this->createMock(AgentSignalSink::class);
        $agent->expects(self::once())->method('deliverSignalToAgent')->willReturnCallback(
            function (string $type, ?string $index, SignalDTO $signal) use ($acceptKey, $serving, $response): void {
                self::assertSame(HilosAgentType::HILOS_CHANGE_LOG, $type);
                self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $signal->data);
                self::assertSame($acceptKey, $signal->data->acceptKey);
                $browserNode = $this->remote->nodeFor($signal->data->acceptKey);
                self::assertSame('a', $browserNode);
                self::assertTrue($serving->sendSignalToClientNode($browserNode, $acceptKey, $response));
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($agent));

        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $frames = array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => $frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerFreezePartDTO
                || $frame instanceof PeerSignalDTO || ($frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::Membership)));
        self::assertCount(6, $frames);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        self::assertSame(PeerTopicName::Membership, $frames[0]->topic);
        self::assertInstanceOf(PeerFreezePartDTO::class, $frames[1]);
        self::assertSame(0, $frames[1]->part);
        self::assertEquals(new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture(null, null)),
            PeerFreezeWireFixture::publication($frames[1], $frames[1]->bytes()));
        self::assertInstanceOf(PeerTopicChangeDTO::class, $frames[2]);
        self::assertSame([PeerTopicName::Membership, $frames[0]->version + 1], [$frames[2]->topic, $frames[2]->version]);
        self::assertEquals(new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsPicture(['open-tab', $acceptKey])),
            $frames[3]);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[4]);
        self::assertSame(PeerTopicName::SourceInterest, $frames[4]->topic);
        self::assertEquals($subscription, $frames[5]->signal);
    }

    public function testTheUnreceivedTailAndChangesBetweenWritersReachTheSameSessionInOrder(): void
    {
        $this->announce(['original']);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $sessionId = $this->network->server('b')->sessionClaimFor('a')->id;
        self::assertSame('a', $this->remote->nodeFor('original'));

        $first->hold('a');
        $this->announce(['in-flight']);
        $this->network->run();
        $first->cut();
        $this->network->run();
        $this->announce(['between-writers']);
        self::assertSame(['original'], $this->remote->remoteAcceptKeys());

        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($sessionId, $this->network->server('b')->sessionClaimFor('a')->id);
        self::assertEquals([
            new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsChange(['in-flight'], ['original'])),
            new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 4, new ConnectionsChange(['between-writers'], ['in-flight'])),
        ], $this->publications($resumed));
        self::assertSame(['between-writers'], $this->remote->remoteAcceptKeys());
    }

    public function testAnEmptyDeltaDoesNotPublishOrConsumeAVersion(): void
    {
        $this->announce([]);
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $this->announce([]);
        $this->announce(['current']);
        $this->network->run();

        self::assertEquals([
            new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([])),
            new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange(['current'], [])),
        ], $this->publications($pipe));
        self::assertSame(['current'], $this->remote->remoteAcceptKeys());
    }

    public function testAGapImmediatelyWithdrawsRoutesUntilTheNextFreshSession(): void
    {
        $this->announce(['original']);
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        $old = $this->network->server('b')->sessionClaimFor('a');
        self::assertSame('a', $this->remote->nodeFor('original'));

        // Recreate a missed topic version on an otherwise consecutive numbered transport.
        $this->network->within('a', function (): void {
            $writer = $this->network->server('a')->activeLinkSnapshot()['b'];
            $change = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 4, new ConnectionsChange(['later'], []));
            self::assertSame(PeerSendAdmission::Accepted, $writer->sendPackedFrame($change, $change->toJson()));
        });
        $this->network->run();
        self::assertSame([], $this->remote->remoteAcceptKeys());

        $pipe->cut();
        $this->network->run();
        $this->announce(['current']);
        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame($old->id, $this->network->server('b')->sessionClaimFor('a')->id);
        self::assertSame([], $this->remote->remoteAcceptKeys());

        $resumed->cut();
        $this->network->run();
        $this->network->outlast('b', 'a');
        $fresh = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($old->id, $this->network->server('b')->sessionClaimFor('a')->id);
        self::assertEquals([
            new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsPicture(['current'])),
        ], $this->publications($fresh));
        self::assertSame(['current'], $this->remote->remoteAcceptKeys());
    }

    public function testDepartureWithdrawsOnlyTheEndedSessionsRoutes(): void
    {
        $this->network->addNode('c');
        $this->registerIndex('c')->diffLocal(['other']);
        $this->announce(['original']);
        $pipe = $this->network->link('a', 'b');
        $this->network->link('c', 'b');
        $this->network->run();
        self::assertSame('a', $this->remote->nodeFor('original'));
        self::assertSame('c', $this->remote->nodeFor('other'));

        $pipe->cut();
        $this->network->run();
        self::assertSame('a', $this->remote->nodeFor('original'));
        $this->network->outlast('b', 'a');
        self::assertNull($this->remote->nodeFor('original'));
        self::assertSame('c', $this->remote->nodeFor('other'));
        self::assertSame(['a'], $this->network->membership('b')->left);
    }

    public function testTheFirstDirectSessionBindsAnOfflineAddressWithoutAddingOtherRecipients(): void
    {
        $this->network->addNode('c');
        $this->registerIndex('c');
        $key = ClusterAcceptKey::compose('b', str_repeat('x', ClusterAcceptKey::RANDOM_LENGTH));
        $this->network->within('a', static function (): void {
            Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('b', 'Node b', NodeRole::Master, []), microtime(true));
        });
        $this->issueClose($key);
        $this->expectClose('b', $key);
        $this->expectNoClose('c');
        $other = $this->network->link('a', 'c');
        $this->network->link('a', 'b');
        $this->network->run();

        $publications = $this->publications($other);
        self::assertCount(3, $publications);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $publications[0]);
        self::assertEquals(new ConnectionsPicture([]), $publications[0]->picture);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $publications[1]);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $publications[2]);
        $orders = $publications[1]->change->putOrders;
        self::assertSame(['b'], array_column($orders, 'to'));
        self::assertSame([$this->network->server('b')->localStart()], array_column($orders, 'toStart'));
        self::assertSame([$orders[0]->id], $publications[2]->change->removeOrders);
    }

    public function testEachLegacyRecipientSettlesOnlyItsOwnDebt(): void
    {
        $this->network->addNode('c');
        $this->registerIndex('c');
        $onB = $this->network->link('a', 'b');
        $onC = $this->network->link('a', 'c');
        $this->network->run();
        $key = 'old-tab';
        $this->expectClose('b', $key, deferFirst: true);
        $this->expectClose('c', $key);
        $this->issueClose($key);
        $this->network->run();

        $toB = $this->publications($onB);
        $toC = $this->publications($onC);
        self::assertSame(['b'], array_column($toB[1]->change->putOrders, 'to'));
        self::assertSame(['c'], array_column($toB[2]->change->putOrders, 'to'));
        $bId = $toB[1]->change->putOrders[0]->id;
        $cId = $toC[2]->change->putOrders[0]->id;
        self::assertSame([$cId], $toC[3]->change->removeOrders);

        $onB->cut();
        $this->network->run();
        $resumed = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame([$bId], $this->publications($resumed)[0]->change->removeOrders);
        $outcomes = $this->publications($resumed, 'b');
        self::assertSame([$bId], array_column($outcomes[0]->change->putApplied, 'id'));
        self::assertEquals($outcomes[0]->change->putApplied, $outcomes[1]->change->removeApplied);
        $cOutcomes = $this->publications($onC, 'c');
        self::assertSame([$cId], array_column($cOutcomes[1]->change->putApplied, 'id'));
        self::assertEquals($cOutcomes[1]->change->putApplied, $cOutcomes[2]->change->removeApplied);
    }

    /**
     * @param string $interruption Point at which the writer or its session retires
     */
    #[TestWith(['writer'], 'undelivered change on a resumed session')]
    #[TestWith(['session'], 'undelivered change on a fresh session')]
    #[TestWith(['offline'], 'publication during the interval without a session')]
    #[TestWith(['publisher restart'], 'an undelivered order ends with its publisher process')]
    public function testPageReleaseKeepsItsOrderAcrossAnInterruption(string $interruption): void
    {
        $key = ClusterAcceptKey::compose('a', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH));
        $this->announce([$key]);
        $issuer = $this->network->server('a');
        $recipient = $this->network->server('b');
        $release = new ConnectionsPageRelease('owner:7', 'delivery', 'first-opening');
        $expected = new ConnectionsOrder(1, 'b', $recipient->localStart(), ConnectionsOrderKind::ReleasePage, $key, pageRelease: $release);
        $receipt = new ConnectionsApplied('a', $issuer->localStart(), 1);
        if ($interruption === 'publisher restart') {
            $this->expectNoClose('b');
        } else {
            $this->expectPageRelease($expected, $receipt);
        }
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $session = $issuer->sessionClaimFor('b')->id;

        $publish = fn () => $this->network->within('a', static fn () =>
            $issuer->publishAddressedPageRelease('b', $expected->toStart, $key, $release));
        $first->hold('a');
        if ($interruption !== 'offline') {
            $publish();
            $this->network->run();
            self::assertCount(1, $this->publications($first));
        }
        $first->cut();
        $this->network->run();
        if ($interruption === 'publisher restart') {
            $this->network->restart('a');
            $this->local = $this->registerIndex('a');
            $this->announce([$key]);
            $replacement = $this->network->link('a', 'b');
            $this->network->run();
            $snapshot = $this->publications($replacement)[0];
            self::assertNotSame($receipt->originStart, $this->network->server('a')->localStart());
            self::assertSame([$key], $snapshot->picture->acceptKeys);
            self::assertSame([], $snapshot->picture->orders);
            return;
        }
        if ($interruption !== 'writer') {
            $this->network->outlast('a', 'b');
        }
        if ($interruption === 'offline') {
            self::assertNull($this->network->within('a', static fn () => $issuer->pageDeliverySession('b')));
            $publish();
        }

        $replacement = $this->network->link('a', 'b');
        $this->network->run();
        $fromIssuer = $this->publications($replacement);
        if ($interruption === 'writer') {
            self::assertSame($session, $issuer->sessionClaimFor('b')->id);
            self::assertEquals([$expected], $fromIssuer[0]->change->putOrders);
        } else {
            self::assertNotSame($session, $issuer->sessionClaimFor('b')->id);
            self::assertSame([$key], $fromIssuer[0]->picture->acceptKeys);
            self::assertEquals([$expected], $fromIssuer[0]->picture->orders);
        }
        self::assertSame([$expected->id], $fromIssuer[1]->change->removeOrders);
    }

    public function testPageReleaseRepeatsItsAppliedRecordWithoutRepeatingTheEffect(): void
    {
        $key = ClusterAcceptKey::compose('a', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH));
        $issuer = $this->network->server('a');
        $recipient = $this->network->server('b');
        $release = new ConnectionsPageRelease('owner', 'delivery', 'first-opening');
        $expected = new ConnectionsOrder(1, 'b', $recipient->localStart(), ConnectionsOrderKind::ReleasePage, $key, pageRelease: $release);
        $receipt = new ConnectionsApplied('a', $issuer->localStart(), $expected->id);
        $this->expectPageRelease($expected, $receipt);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $session = $issuer->sessionClaimFor('b')->id;
        $first->hold('b');
        $this->network->within('a', static fn () => $issuer->publishAddressedPageRelease('b', $expected->toStart, $key, $release));
        $this->network->run();
        self::assertEquals([$expected], $this->publications($first)[1]->change->putOrders);
        self::assertCount(1, $this->publications($first, 'b'));
        $first->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');

        $next = $this->network->link('a', 'b');
        $this->network->run();
        self::assertNotSame($session, $issuer->sessionClaimFor('b')->id);
        $fromIssuer = $this->publications($next);
        $fromRecipient = $this->publications($next, 'b');
        self::assertEquals([$expected], $fromIssuer[0]->picture->orders);
        self::assertEquals([$receipt], $fromRecipient[0]->picture->applied);
        self::assertSame([$expected->id], $fromIssuer[1]->change->removeOrders);
        self::assertEquals([$receipt], $fromRecipient[1]->change->removeApplied);
    }

    /**
     * @param bool $restart Whether the intended recipient starts anew before seeing the release
     * @param bool $queued Whether earlier debt is still binding when the release is requested
     */
    #[TestWith([false, false], 'original process with a neighbor subscribed')]
    #[TestWith([true, false], 'a new process at the recipient node')]
    #[TestWith([true, true], 'queued release keeps the historical start behind the first order')]
    public function testPageReleaseTargetsOnlyItsOriginalNodeAndStart(bool $restart, bool $queued): void
    {
        $issuer = $this->network->server('a');
        $recipient = $this->network->server('b');
        $key = ClusterAcceptKey::compose('a', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH));
        $release = new ConnectionsPageRelease('owner', 'delivery', 'first-opening');
        $expected = new ConnectionsOrder(
            $queued ? 2 : 1, 'b', $recipient->localStart(), ConnectionsOrderKind::ReleasePage, $key, pageRelease: $release,
        );
        $receipt = new ConnectionsApplied('a', $issuer->localStart(), $expected->id);

        $this->network->addNode('c');
        $this->registerIndex('c');
        $this->expectNoClose('c');
        $neighbor = $this->network->link('a', 'c');
        $this->network->run();
        $work = new SplQueue();
        $earlier = null;
        if ($queued) {
            $earlier = new ConnectionsGroupRequest(
                ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)),
                new ConnectionsGroupOperation(ConnectionsOrderKind::LeaveGroupFamily, 2, family: 'cart'),
            );
            $this->network->within('a', static fn () => $issuer->requestSocketGroupOrder($earlier));
            $issuer->setSourceInterestDelivery(static function (Closure $delivery) use ($work): void {
                $work->enqueue($delivery(SignalDispatcherFixture::direct()));
            });
        }
        $first = $this->network->link('a', 'b');
        $this->network->run();
        if (!$restart) {
            $this->expectPageRelease($expected, $receipt);
        }
        $first->hold('a');
        $this->network->within('a', static fn () => $issuer->publishAddressedPageRelease('b', $expected->toStart, $key, $release));
        $this->network->run();

        if ($queued) {
            self::assertNull($earlier->publishedOrder);
            self::assertCount(1, $this->publications($neighbor));
        } else {
            self::assertEquals([$expected], $this->publications($neighbor)[1]->change->putOrders);
        }

        if ($restart) {
            $this->network->restart('b');
            $this->registerIndex('b');
            self::assertNotSame($expected->toStart, $this->network->server('b')->localStart());
            if ($queued) {
                $sink = $this->createMock(ClientSignalSink::class);
                $sink->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(
                    static function (ConnectionsOrder $order): Generator {
                        yield;
                        self::assertSame(ConnectionsOrderKind::LeaveGroupFamily, $order->kind);
                        return ConnectionOrderResult::Applied;
                    },
                );
                $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
            } else {
                $this->expectNoClose('b');
            }
            $next = $this->network->link('a', 'b');
        } else {
            $first->release('a');
            $next = $first;
        }
        $this->network->run();
        if ($queued) {
            $drain = static function () use ($work): void {
                while (!$work->isEmpty()) {
                    foreach ($work->dequeue() as $_) {
                    }
                }
            };
            $this->network->within('a', $drain);
            $this->network->run();
            $this->network->within('a', $drain);
            self::assertNotNull($earlier->publishedOrder);
            self::assertEquals([$earlier->publishedOrder, $expected], $this->publications($next)[0]->picture->orders);
            self::assertEquals([$earlier->publishedOrder], $this->publications($neighbor)[1]->change->putOrders);
            self::assertEquals([$expected], $this->publications($neighbor)[2]->change->putOrders);
        } elseif ($restart) {
            self::assertEquals([$expected], $this->publications($next)[0]->picture->orders);
        }
        $applied = [];
        foreach ($this->publications($next, 'b') as $frame) {
            if ($frame instanceof PeerTopicChangeDTO) {
                $applied = [...$applied, ...$frame->change->putApplied];
            }
        }
        self::assertEquals($receipt, $applied[$queued ? 1 : 0]);
        self::assertCount(1, $this->publications($neighbor, 'c'));
    }

    public function testAnUnreceivedOutcomeSurvivesANewLogicalSessionWithoutRepeatingTheEffect(): void
    {
        $key = 'old-tab';
        $this->expectClose('b', $key);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $prior = $this->network->server('a')->sessionClaimFor('b');
        $first->hold('b');
        $this->issueClose($key);
        $this->network->run();

        $issued = $this->publications($first)[1]->change->putOrders;
        self::assertSame([$key], array_column($issued, 'acceptKey'));
        $first->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $next = $this->network->link('a', 'b');
        $this->network->run();

        self::assertNotSame($prior->id, $this->network->server('a')->sessionClaimFor('b')->id);
        $fromA = $this->publications($next);
        $fromB = $this->publications($next, 'b');
        self::assertEquals($issued, $fromA[0]->picture->orders);
        self::assertSame([$issued[0]->id], array_column($fromB[0]->picture->applied, 'id'));
        self::assertSame([$issued[0]->id], $fromA[1]->change->removeOrders);
        self::assertEquals($fromB[0]->picture->applied, $fromB[1]->change->removeApplied);
    }

    public function testANewPublisherStartRetiresTheOutcomeOfItsPreviousStart(): void
    {
        $key = 'old-tab';
        $this->expectClose('b', $key);
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $first->hold('b');
        $this->issueClose($key);
        $this->network->run();

        $this->network->restart('a');
        $this->registerIndex('a');
        $next = $this->network->link('a', 'b');
        $this->network->run();

        $fromB = $this->publications($next, 'b');
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $fromB[0]);
        self::assertSame([], $fromB[0]->picture->applied);
    }

    public function testANewPublisherStartRetiresOnlyItsObservedBrowserJoins(): void
    {
        $issuer = $this->network->server('a');
        $recipient = $this->network->server('b');
        $key = ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
        $observed = new ConnectionsGroupRequest(
            $key, new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 2, 'cart:a', [], groupJoinAttemptId: 'old-opening'),
        );
        $unseen = new ConnectionsGroupRequest(
            $key, new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 2, 'cart:a', [], groupJoinAttemptId: 'unseen-opening'),
        );
        $retired = [];
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(static function (): Generator {
            yield from [];
            return ConnectionOrderResult::Deferred;
        });
        $sink->expects(self::once())->method('retirePeerGroupJoin')->willReturnCallback(
            static function (ConnectionsOrder $order) use (&$retired): void {
                $retired[] = $order;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $this->network->within('a', static fn () => $issuer->requestSocketGroupOrder($observed));
        $this->network->run();
        self::assertSame([], $retired);
        $first->hold('a');
        $this->network->within('a', static fn () => $issuer->requestSocketGroupOrder($unseen));
        $this->network->run();

        $this->network->restart('a');
        $this->registerIndex('a');
        $this->network->link('a', 'b');
        $this->network->run();

        self::assertSame([$observed->publishedOrder->id], array_column($retired, 'id'));
        self::assertSame([$recipient->localStart()], array_column($retired, 'toStart'));
        self::assertSame('old-opening', $retired[0]->groupOperation->groupJoinAttemptId);
    }

    public function testANewPublisherCanReuseItsFirstNumberDuringTheLocalFreezeBootstrap(): void
    {
        $effects = [];
        $server = $this->network->server('b');
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::exactly(2))->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order, ConnectionsApplied $identity) use (&$effects, $server): Generator {
                yield;
                $effects[] = [$order->id, $order->acceptKey, $identity->originStart, $server->hasActiveLinkToNode('a')];
                return ConnectionOrderResult::Applied;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $first->hold('b');
        $oldStart = $this->network->server('a')->localStart();
        $this->issueReassessment('old-tab');
        $this->network->run();
        self::assertSame([[1, 'old-tab', $oldStart, true]], $effects);

        $this->network->restart('a');
        $this->registerIndex('a');
        $newStart = $this->network->server('a')->localStart();
        $this->network->within('a', static function (): void {
            Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('b', 'Node b', NodeRole::Master, []), microtime(true));
        });
        $this->issueReassessment('new-tab');

        $loop = new EventLoop();
        $this->network->within('b', static function () use ($server, $loop): void {
            $server->retainLocalFreezeWindowInput(new FreezeWindowInput('window', null, array_map(
                static fn (int $number): FreezeWindowAdmission => new FreezeWindowAdmission(
                    hash('sha256', "code-{$number}"), hash('sha256', "session-{$number}"),
                ),
                range(1, 64),
            )));
            $server->attachEventLoop($loop);
        });
        try {
            $next = $this->network->link('a', 'b');
            for ($turn = 0; $turn < 64 && count($effects) < 2; ++$turn) {
                $this->network->run();
                $this->network->within('b', $loop->tick(...));
            }
            self::assertSame([[1, 'old-tab', $oldStart, true], [1, 'new-tab', $newStart, false]], $effects);
            self::assertTrue($this->publications($next)[0]->frameDelivery()->carriesAfter());
            for ($turn = 0; $turn < 128 && count($this->publications($next)) < 2; ++$turn) {
                $this->network->within('b', $loop->tick(...));
                $this->network->run();
            }
            $acknowledgment = $this->publications($next, 'b')[0]->picture->applied;
            self::assertEquals([new ConnectionsApplied('a', $newStart, 1)], $acknowledgment);
            self::assertSame([1], $this->publications($next)[1]->change->removeOrders);
        } finally {
            $this->network->within('b', $server->detachEventLoop(...));
            $loop->close();
        }
    }

    public function testANewRecipientProcessConfirmsAbsenceWithoutClosingItsSockets(): void
    {
        $key = 'old-tab';
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $start = $this->network->server('b')->localStart();
        $first->cut();
        $this->network->run();
        $this->issueClose($key);
        $this->network->restart('b');
        $this->registerIndex('b');
        $this->expectNoClose('b');
        $next = $this->network->link('a', 'b');
        $this->network->run();

        $fromA = $this->publications($next);
        $orders = $fromA[0]->picture->orders;
        self::assertSame([$start], array_column($orders, 'toStart'));
        self::assertSame([$orders[0]->id], $fromA[1]->change->removeOrders);
        $fromB = $this->publications($next, 'b');
        self::assertSame([$orders[0]->id], array_column($fromB[1]->change->putApplied, 'id'));
        self::assertEquals($fromB[1]->change->putApplied, $fromB[2]->change->removeApplied);
    }

    /**
     * @param bool $witnessed Whether a neighbour already authenticated the recipient
     * @param bool $restart Whether the recipient serving the new group is a new process
     */
    #[TestWith([true, false], 'same start')]
    #[TestWith([true, true], 'replacement start')]
    #[TestWith([false, false], 'node id only')]
    public function testTheFirstDirectSessionUsesOnlyTheWitnessedGroupRemovalAddress(bool $witnessed, bool $restart): void
    {
        $key = 'group-tab';
        $group = 'fixture-group';
        $original = $this->network->server('b')->localStart();
        if ($witnessed) {
            $this->network->addNode('c');
            $this->registerIndex('c');
            $this->network->link('a', 'c');
            $this->network->link('b', 'c');
            $this->network->run();
        } else {
            $this->network->within('a', static function (): void {
                Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('b', 'Node b', NodeRole::Master, []), microtime(true));
            });
        }
        self::assertNull($this->network->server('a')->sessionClaimFor('b'));

        $this->issueGroupLeave($key, 2);
        if ($restart) {
            $this->network->restart('b');
            $this->registerIndex('b');
        }
        $registry = new SubscriptionRegistry();
        $registry->subscribeToGroup($key, $group, [], $restart ? 3 : 2);
        $applies = $witnessed && !$restart;
        $this->registerGroupSink('b', $registry, $applies ? 1 : 0);

        $direct = $this->network->link('a', 'b');
        $this->network->run();

        $fromA = $this->publications($direct);
        $orders = array_values(array_filter($fromA[0]->picture->orders, static fn (ConnectionsOrder $order): bool => $order->to === 'b'));
        self::assertSame($applies ? [] : [$key], $registry->acceptKeysForGroup($group));
        $fromB = $this->publications($direct, 'b');
        if (!$witnessed) {
            self::assertSame([], $orders);
            self::assertCount(1, $fromA);
            self::assertCount(1, $fromB);
            return;
        }
        self::assertCount(1, $orders);
        self::assertSame($original, $orders[0]->toStart);
        self::assertSame($key, $orders[0]->acceptKey);
        self::assertSame(2, $orders[0]->throughMembershipGeneration);
        self::assertSame([$orders[0]->id], array_column($fromB[1]->change->putApplied, 'id'));
        self::assertSame([$orders[0]->id], $fromA[1]->change->removeOrders);
    }

    /**
     * @param bool $lastDirect Whether the publisher authenticated the original process
     * @param bool $currentDirect Whether the publisher has a session with the current process at issue
     * @param bool $restart Whether the witnesses saw different processes
     */
    #[TestWith([true, false, true], 'last direct start and a neighbor')]
    #[TestWith([false, false, true], 'two neighbors with different starts')]
    #[TestWith([false, true, true], 'current session and a neighbor')]
    #[TestWith([false, false, false], 'two neighbors with the same start')]
    public function testGroupRemovalAddressesEveryWitnessedStart(bool $lastDirect, bool $currentDirect, bool $restart): void
    {
        $key = 'group-tab';
        $original = $this->network->server('b')->localStart();
        if ($lastDirect) {
            $this->network->link('a', 'b');
        } else {
            $this->network->addNode('c');
            $this->registerIndex('c');
            $this->network->link('a', 'c');
            $this->network->link('b', 'c');
        }
        $this->network->run();

        if ($restart) {
            $this->network->restart('b');
            $this->registerIndex('b');
        }
        $current = $this->network->server('b')->localStart();
        if (!$currentDirect) {
            $witness = $lastDirect ? 'c' : 'd';
            $this->network->addNode($witness);
            $this->registerIndex($witness);
            $this->network->link('a', $witness);
            $this->network->link('b', $witness);
        }
        $direct = $currentDirect ? $this->network->link('a', 'b') : null;
        $this->network->run();
        if ($lastDirect) {
            $this->network->outlast('a', 'b');
        }
        if (!$currentDirect) {
            self::assertNull($this->network->server('a')->sessionClaimFor('b'));
        }

        $registry = new SubscriptionRegistry();
        $registry->subscribeToGroup($key, 'previous-group', [], 2);
        $registry->subscribeToGroup($key, 'later-group', [], 3);
        $this->registerGroupSink('b', $registry, 1);
        $this->issueGroupLeave($key, 2);
        $this->network->run();
        if ($direct === null) {
            $direct = $this->network->link('a', 'b');
            $this->network->run();
        }

        $orders = [];
        $removals = [];
        foreach ($this->publications($direct) as $frame) {
            $issued = $frame instanceof PeerTopicSnapshotDTO ? $frame->picture->orders : $frame->change->putOrders;
            foreach ($issued as $order) {
                if ($order->to === 'b') {
                    $orders[] = $order;
                }
            }
            if ($frame instanceof PeerTopicChangeDTO && $frame->change->removeOrders !== []) {
                $removals[] = $frame->change->removeOrders;
            }
        }

        $addresses = $restart ? [$original, $current] : [$original];
        $issuedStarts = array_column($orders, 'toStart');
        sort($addresses, SORT_STRING);
        sort($issuedStarts, SORT_STRING);
        self::assertSame($addresses, $issuedStarts);
        $acknowledgments = [];
        foreach ($this->publications($direct, 'b') as $frame) {
            if ($frame instanceof PeerTopicChangeDTO && $frame->change->putApplied !== []) {
                $acknowledgments[] = array_column($frame->change->putApplied, 'id');
            }
        }
        $ids = array_column($orders, 'id');
        self::assertCount(count($orders), array_unique($ids));
        $settled = array_map(static fn (int $id): array => [$id], $ids);
        self::assertEqualsCanonicalizing($settled, $acknowledgments);
        self::assertEqualsCanonicalizing($settled, $removals);
        foreach ($orders as $order) {
            self::assertSame($key, $order->acceptKey);
            self::assertSame(2, $order->throughMembershipGeneration);
        }
        self::assertSame([], $registry->acceptKeysForGroup('previous-group'));
        self::assertSame([$key], $registry->acceptKeysForGroup('later-group'));
    }

    public function testAnOfflineSlaveReceivesTheGroupRemovalOnItsFreshSession(): void
    {
        $key = 'group-tab';
        $group = 'fixture-group';
        $slave = 's';
        $this->network->addNode($slave, NodeRole::Slave);
        $this->registerIndex($slave);
        $registry = new SubscriptionRegistry();
        $registry->subscribeToGroup($key, $group, [], 2);
        $this->registerGroupSink($slave, $registry, 1);
        $initial = $this->network->link('a', $slave);
        $this->network->run();
        $initial->cut();
        $this->network->run();
        $this->network->outlast('a', $slave);

        $this->issueGroupLeave($key, 2);
        $next = $this->network->link('a', $slave);
        $this->network->run();

        $orders = $this->publications($next)[0]->picture->orders;
        self::assertSame([$slave], array_column($orders, 'to'));
        self::assertSame([], $registry->acceptKeysForGroup($group));
        $registry->subscribeToGroup($key, $group, [], 3);
        $registry->unsubscribeFromAllGroups($key, 2);
        self::assertSame([$key], $registry->acceptKeysForGroup($group));
        self::assertSame([$orders[0]->id], $this->publications($next)[1]->change->removeOrders);
    }

    public function testAGroupOutcomeLostOnTheWireRemainsInTheSlavesNextSnapshot(): void
    {
        $key = 'group-tab';
        $group = 'fixture-group';
        $slave = 's';
        $this->network->addNode($slave, NodeRole::Slave);
        $this->registerIndex($slave);
        $registry = new SubscriptionRegistry();
        $registry->subscribeToGroup($key, $group, [], 2);
        $this->registerGroupSink($slave, $registry, 1);
        $first = $this->network->link('a', $slave);
        $this->network->run();

        $first->hold($slave);
        $this->issueGroupLeave($key, 2);
        $this->network->run();
        $orders = $this->publications($first)[1]->change->putOrders;
        self::assertCount(1, $orders);
        self::assertSame([], $registry->acceptKeysForGroup($group));

        $registry->subscribeToGroup($key, $group, [], 3);
        $first->cut();
        $this->network->run();
        $this->network->outlast('a', $slave);
        $next = $this->network->link('a', $slave);
        $this->network->run();

        self::assertSame([$key], $registry->acceptKeysForGroup($group));
        $fromA = $this->publications($next);
        $fromSlave = $this->publications($next, $slave);
        self::assertEquals($orders, $fromA[0]->picture->orders);
        self::assertSame([$orders[0]->id], array_column($fromSlave[0]->picture->applied, 'id'));
        self::assertSame([$orders[0]->id], $fromA[1]->change->removeOrders);
        self::assertEquals($fromSlave[0]->picture->applied, $fromSlave[1]->change->removeApplied);
    }

    public function testSocketGroupRequestsBindToOneStartAndResumeInOrderOnAReadinessFact(): void
    {
        $this->network->addNode('c');
        $this->registerIndex('c');
        $this->expectNoClose('c');
        $neighbor = $this->network->link('a', 'c');
        $this->network->link('b', 'c');
        $this->network->run();
        $key = ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
        $compare = new ConnectionsGroupRequest($key, new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 2, family: 'cart'));
        $leave = new ConnectionsGroupRequest($key, throughMembershipGeneration: 2);
        $issuer = $this->network->server('a');
        $recipient = $this->network->server('b');
        $this->network->within('a', static function () use ($issuer, $compare, $leave): void {
            $issuer->requestSocketGroupOrder($compare);
            $issuer->requestSocketGroupOrder($leave);
        });
        $this->network->run();
        self::assertCount(1, $this->publications($neighbor));

        $ready = false;
        $visits = [];
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::exactly(3))->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order) use ($recipient, &$ready, &$visits): Generator {
                yield from [];
                self::assertSame('b', $order->to);
                self::assertSame($recipient->localStart(), $order->toStart);
                $visits[] = $order->kind;
                return match (true) {
                    !$ready => ConnectionOrderResult::Deferred,
                    $order->kind === ConnectionsOrderKind::CompareGroupFamily => ConnectionOrderResult::Empty,
                    default => ConnectionOrderResult::Applied,
                };
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $direct = $this->network->link('a', 'b');
        $this->network->run();
        $snapshot = $this->publications($direct)[0];
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $snapshot);
        self::assertSame(['b', 'b'], array_column($snapshot->picture->orders, 'to'));
        self::assertSame([ConnectionsOrderKind::CompareGroupFamily], $visits);
        self::assertNull($compare->result);
        self::assertNull($leave->result);

        $ready = true;
        $this->network->within('b', static fn () => $recipient->resumeConnectionsOrdersOnLocalFact(false));
        $this->network->run();
        self::assertSame(
            [ConnectionsOrderKind::CompareGroupFamily, ConnectionsOrderKind::CompareGroupFamily, ConnectionsOrderKind::LeaveGroups],
            $visits,
        );
        self::assertSame(ConnectionOrderResult::Empty, $compare->result);
        self::assertSame(ConnectionOrderResult::Applied, $leave->result);
    }

    #[TestWith([false], 'a new writer of the witnessed start')]
    #[TestWith([true], 'a new socket master start')]
    public function testTheFirstBrowserJoinWaitsForEarlierOrdersAtItsWitnessedStart(bool $restart): void
    {
        $issuer = $this->network->server('a');
        $socket = $this->network->server('b');
        $key = ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
        $this->network->within('a', static function (): void {
            Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of('b', 'Node b', NodeRole::Master, []), microtime(true));
        });
        $this->issueReassessment($key, new FreezeWindowReassessment(
            static fn (): FreezeReassessmentDecision => FreezeReassessmentDecision::Release,
            static fn () => self::fail('The reassessment is already authorized'),
        ));
        $leave = new ConnectionsGroupRequest($key, new ConnectionsGroupOperation(ConnectionsOrderKind::LeaveGroupFamily, 2, family: 'cart'));
        $this->network->within('a', static fn () => $issuer->requestSocketGroupOrder($leave));

        $work = new SplQueue();
        $issuer->setSourceInterestDelivery(static function (Closure $delivery) use ($work): void {
            $work->enqueue($delivery(SignalDispatcherFixture::direct()));
        });
        $issuer->setRtSyncStreamWake(static function (): void {});
        $drain = static function () use ($work): void {
            while (!$work->isEmpty()) {
                foreach ($work->dequeue() as $_) {
                }
            }
        };
        $sessions = new ReflectionProperty($issuer, 'sessions');
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $original = $sessions->getValue($issuer)['b'];
        $stream = $original->rtSyncStream();
        $this->network->within('a', static function () use ($stream, $drain, $key): void {
            $stream->send(new RtSyncDeletedSignalData('connections', $key), 'a');
            $drain();
        });
        self::assertNull($leave->publishedOrder);
        self::assertSame(1, (new ReflectionProperty($original, 'waitingWindowTurns'))->getValue($original));

        $results = [];
        $join = new ConnectionsGroupRequest(
            $key, new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 2, 'cart:a', [], groupJoinAttemptId: 'first-browser-join'),
            complete: static function (ConnectionOrderResult $result) use (&$results): void {
                $results[] = $result;
            },
        );
        $this->network->within('a', static fn () => $issuer->requestSocketGroupOrder($join, $original));
        self::assertNull($join->publishedOrder);

        $writer = $original->writer();
        if ($restart) {
            $this->network->restart('b');
            $this->registerIndex('b');
        } else {
            $first->cut();
            $this->network->run();
        }
        $visits = [];
        $sink = $this->createStub(ClientSignalSink::class);
        $sink->method('applyConnectionOrder')->willReturnCallback(static function (ConnectionsOrder $order) use (&$visits): Generator {
            yield;
            $visits[] = $order;
            return ConnectionOrderResult::Applied;
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $this->network->link('a', 'b');
        $this->network->run();
        $recipient = $sessions->getValue($issuer)['b'];
        self::assertNotSame($writer, $recipient->writer());
        $this->network->within('a', static function () use ($stream, $drain, $restart): void {
            if (!$restart) {
                while ($stream->pump(new RtWorkBudget())) {
                }
            }
            $drain();
        });
        $this->network->run();
        $this->network->within('a', $drain);
        self::assertNotNull($leave->publishedOrder);
        if ($restart) {
            self::assertNotSame($socket->localStart(), $recipient->remoteStart);
            self::assertNull($join->publishedOrder);
            self::assertSame([ConnectionOrderResult::Absent], $results);
            self::assertSame(
                $leave->publishedOrder->id + 1,
                (new ReflectionProperty($issuer, 'connectionsOrders'))->getValue($issuer)->nextId(),
            );
            return;
        }
        self::assertSame($original, $recipient);
        self::assertNotNull($join->publishedOrder);
        self::assertSame($leave->publishedOrder->id + 1, $join->publishedOrder->id);
        self::assertSame('b', $join->publishedOrder->to);
        self::assertSame($socket->localStart(), $join->publishedOrder->toStart);
        $groups = array_values(array_filter($visits, static fn (ConnectionsOrder $order): bool => $order->groupOperation !== null));
        self::assertSame([$leave->publishedOrder->id, $join->publishedOrder->id], array_column($groups, 'id'));
        self::assertSame([ConnectionOrderResult::Applied], $results);
    }

    public function testRevocationKeepsThePublishedJoinAddressAheadOfAnUnboundTail(): void
    {
        $this->network->addNode('c');
        $this->registerIndex('c');
        $this->expectNoClose('c');
        $neighbor = $this->network->link('a', 'c');
        $issuer = $this->network->server('a');
        $recipient = $this->network->server('b');
        $key = ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
        $join = new ConnectionsGroupRequest(
            $key, new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 2, 'cart:a', [], groupJoinAttemptId: 'original-join'),
        );
        $results = [];
        $revocation = new ConnectionsGroupRequest(
            $key, $join->browserJoinRevocation(),
            complete: static function (ConnectionOrderResult $result) use (&$results): void {
                $results[] = $result;
            },
        );
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(static function (): Generator {
            yield from [];
            return ConnectionOrderResult::Deferred;
        });
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $this->network->within('a', static fn () => $issuer->requestSocketGroupOrder($join));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $published = $this->publications($neighbor)[1];
        $order = $published->change->putOrders[0];
        self::assertSame($recipient->localStart(), $order->toStart);

        $first->cut();
        $this->network->run();
        $this->network->within('a', static function () use ($issuer, $key, $join, $revocation): void {
            // Leave the next request at the boundary before the direct binding pass reaches it.
            $orders = (new ReflectionProperty($issuer, 'connectionsOrders'))->getValue($issuer);
            $orders->requestGroup('b', null, new ConnectionsGroupRequest($key, throughMembershipGeneration: 2));
            $join->cancel();
            $issuer->revokeSocketGroupJoin($revocation, $join->publishedOrder);
        });
        $this->network->run();

        $changes = $this->publications($neighbor);
        self::assertCount(3, $changes);
        $revoked = $changes[2];
        self::assertSame($published->version + 1, $revoked->version);
        self::assertSame([$order->id], $revoked->change->removeOrders);
        self::assertCount(1, $revoked->change->putOrders);
        $revoke = $revoked->change->putOrders[0];
        self::assertSame(ConnectionsOrderKind::RevokeGroupJoin, $revoke->kind);
        self::assertSame($order->to, $revoke->to);
        self::assertSame($order->toStart, $revoke->toStart);

        $this->network->restart('b');
        $this->registerIndex('b');
        $successor = $this->createMock(ClientSignalSink::class);
        $successor->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order): Generator {
                yield from [];
                self::assertSame(ConnectionsOrderKind::LeaveGroups, $order->kind);
                return ConnectionOrderResult::Applied;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($successor));
        $next = $this->network->link('a', 'b');
        $this->network->run();
        self::assertEquals($revoke, $this->publications($next)[0]->picture->orders[0]);
        self::assertSame([ConnectionOrderResult::Absent], $results);
    }

    public function testRevocationBeforeTheFirstDirectBindingSkipsTheCanceledJoin(): void
    {
        $issuer = $this->network->server('a');
        $key = ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
        $join = new ConnectionsGroupRequest(
            $key, new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 2, 'cart:a', [], groupJoinAttemptId: 'original-join'),
        );
        $revocation = new ConnectionsGroupRequest($key, $join->browserJoinRevocation());
        $this->network->within('a', static function () use ($issuer, $join, $revocation): void {
            $issuer->requestSocketGroupOrder($join);
            $join->cancel();
            $issuer->revokeSocketGroupJoin($revocation, null);
        });
        $direct = $this->network->link('a', 'b');
        $this->network->run();

        $orders = $this->publications($direct)[0]->picture->orders;
        self::assertSame([ConnectionsOrderKind::RevokeGroupJoin], array_column($orders, 'kind'));
        self::assertSame([$this->network->server('b')->localStart()], array_column($orders, 'toStart'));
    }

    public function testTheLostGroupComparisonKeepsItsOriginalResultAcrossSessionsAndReleasesItOnRemoval(): void
    {
        $key = ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
        $comparison = new ConnectionsGroupRequest(
            $key, new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 2, 'cart:a', family: 'cart'),
        );
        $selection = ConnectionOrderResult::Empty;
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(
            static function () use (&$selection): Generator {
                yield from [];
                return $selection;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $first->hold('b');
        $this->network->within('a', fn () => $this->network->server('a')->requestSocketGroupOrder($comparison));
        $this->network->run();
        self::assertNull($comparison->result);

        $selection = ConnectionOrderResult::Different;
        $first->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $next = $this->network->link('a', 'b');
        $this->network->run();

        $orders = $this->publications($next)[0]->picture->orders;
        $fromSocket = $this->publications($next, 'b');
        $applied = $fromSocket[0]->picture->applied;
        self::assertSame([ConnectionOrderResult::Empty], array_column($applied, 'groupResult'));
        self::assertSame(ConnectionOrderResult::Empty, $comparison->result);
        self::assertSame([$orders[0]->id], $this->publications($next)[1]->change->removeOrders);
        self::assertEquals($applied, $fromSocket[1]->change->removeApplied);
    }

    #[TestWith([false], 'comparison receipt')]
    #[TestWith([true], 'revocation receipt')]
    public function testTheUndeliveredGroupResultReplaysOnceAfterWriterReplacement(bool $revoking): void
    {
        $issuer = $this->network->server('a');
        $socketMaster = $this->network->server('b');
        $request = new ConnectionsGroupRequest(
            ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)),
            $revoking ? new ConnectionsGroupOperation(ConnectionsOrderKind::RevokeGroupJoin, 2, 'cart:a', groupJoinAttemptId: 'original-join')
                : new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 2, 'cart:a', family: 'cart'),
        );
        $appliedOrder = null;
        $result = $revoking ? ConnectionOrderResult::Applied : ConnectionOrderResult::Empty;
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order) use (&$appliedOrder, $result): Generator {
                yield from [];
                $appliedOrder = $order;
                return $result;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $issuerWriter = $issuer->activeLinkSnapshot()['b'];
        $socketWriter = $socketMaster->activeLinkSnapshot()['a'];
        $sessionId = $issuer->sessionClaimFor('b')->id;

        $first->hold('b');
        $this->network->within('a', static fn () => $issuer->requestSocketGroupOrder($request));
        $this->network->run();
        $published = $this->publications($first)[1];
        self::assertInstanceOf(PeerTopicChangeDTO::class, $published);
        self::assertCount(1, $published->change->putOrders);
        $orderId = $published->change->putOrders[0]->id;
        self::assertSame($orderId, $appliedOrder->id);
        self::assertSame($socketMaster->localStart(), $appliedOrder->toStart);

        $replacement = $this->network->link('a', 'b');
        // Let the welcome arrive and hold the acceptor's subsequent decision.
        $replacement->dialerEnd()->onReadBatch = static function () use ($replacement): void {
            $replacement->hold('b');
        };
        $this->network->run();
        $replacement->dialerEnd()->onReadBatch = null;
        $decision = new PeerResumeDecisionDTO($sessionId, true)->toJson();
        self::assertSame(new PeerResumeConfirmDTO($sessionId)->toJson(), $replacement->deliveredFrames('a')[1]);
        self::assertSame($decision . "\n", $replacement->dialerEnd()->heldInput());
        self::assertSame($issuerWriter, $issuer->activeLinkSnapshot()['b']);
        self::assertSame($socketWriter, $socketMaster->activeLinkSnapshot()['a']);
        self::assertNull($request->result);

        $replacement->release('b');
        $this->network->settleResumeBeforeOldClose($replacement, 'a', 'b');
        $this->network->run();
        self::assertSame($decision, $replacement->deliveredFrames('b')[1]);
        self::assertTrue($first->isCut());
        self::assertSame($sessionId, $issuer->sessionClaimFor('b')->id);
        self::assertSame($result, $request->result);

        $receipt = new ConnectionsApplied('a', $issuer->localStart(), $orderId, $result);
        $fromSocket = $this->publications($replacement, 'b');
        $fromIssuer = $this->publications($replacement);
        self::assertCount(2, $fromSocket);
        self::assertCount(1, $fromIssuer);
        self::assertEquals([$receipt], $fromSocket[0]->change->putApplied);
        self::assertSame([$orderId], $fromIssuer[0]->change->removeOrders);
        self::assertEquals([$receipt], $fromSocket[1]->change->removeApplied);
    }

    public function testANewSocketMasterStartSettlesAnOldGroupOrderAsAbsent(): void
    {
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $start = $this->network->server('b')->localStart();
        $first->cut();
        $this->network->run();
        $request = new ConnectionsGroupRequest(
            ClusterAcceptKey::compose('b', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)),
            new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 2, 'cart:a', []),
        );
        $this->network->within('a', fn () => $this->network->server('a')->requestSocketGroupOrder($request));
        $this->network->restart('b');
        $this->registerIndex('b');
        $this->expectNoClose('b');
        $next = $this->network->link('a', 'b');
        $this->network->run();
        self::assertSame([$start], array_column($this->publications($next)[0]->picture->orders, 'toStart'));
        self::assertSame(ConnectionOrderResult::Absent, $request->result);
        self::assertSame([ConnectionOrderResult::Absent], array_column($this->publications($next, 'b')[1]->change->putApplied, 'groupResult'));
    }

    #[TestWith([false, true, false], 'by exact keys with a witnessed start')]
    #[TestWith([true, true, false], 'by user with a witnessed start')]
    #[TestWith([true, false, false], 'by user before the first direct handshake')]
    #[TestWith([false, true, true], 'by exact keys when the recipient starts anew')]
    public function testAnOfflineSlaveReceivesReassessmentAndSettlesItsOrders(bool $byUser, bool $witnessed, bool $restart): void
    {
        $slave = 's';
        $this->network->addNode($slave, NodeRole::Slave);
        $this->registerIndex($slave);
        $sink = $this->createMock(ClientSignalSink::class);
        $delivered = [];
        $sink->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order, ConnectionsApplied $identity) use (&$delivered): Generator {
                yield;
                $delivered[] = $order;
                return ConnectionOrderResult::Applied;
            },
        );
        $this->network->within($slave, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        if ($witnessed) {
            $initial = $this->network->link('a', $slave);
            $this->network->run();
            $initial->cut();
            $this->network->run();
            $this->network->outlast('a', $slave);
        } else {
            $this->network->within('a', static function () use ($slave): void {
                Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of($slave, 'Offline slave', NodeRole::Slave, []), microtime(true));
            });
        }

        $type = $byUser ? SignalTypeConstants::PAGE_ACCESS_REASSESS_USER : SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS;
        $data = $byUser ? new PageAccessReassessUserSignalData(41) : new PageAccessReassessConnectionsSignalData(['tab-a', 'tab-b']);
        $this->network->within('a', fn () => $this->network->server('a')->broadcastPageAccessReassess(
            new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType($type), new SignalName($type), $data),
        ));
        self::assertSame([], $delivered);
        $issuedTo = $this->network->server($slave)->localStart();
        if ($restart) {
            $this->network->restart($slave);
            $this->registerIndex($slave);
            $this->network->within($slave, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
            self::assertNotSame($issuedTo, $this->network->server($slave)->localStart());
        }

        $first = $this->network->link('a', $slave);
        $this->network->run();
        $issued = $this->publications($first)[0]->picture->orders;
        self::assertSame($byUser ? [41] : ['tab-a', 'tab-b'], array_column($issued, $byUser ? 'userId' : 'acceptKey'));
        self::assertSame([$slave], array_values(array_unique(array_column($issued, 'to'))));
        self::assertSame([$issuedTo], array_values(array_unique(array_column($issued, 'toStart'))));
        self::assertEquals($issued, $delivered);
        self::assertSame(array_column($issued, 'id'), array_merge(...array_map(
            static fn (PeerTopicChangeDTO $change): array => $change->change->removeOrders,
            array_slice($this->publications($first), 1),
        )));
    }

    #[TestWith([true, FreezeReassessmentDecision::Release], 'offline recipient with a witnessed start')]
    #[TestWith([false, FreezeReassessmentDecision::Release], 'offline recipient before its first authenticated start')]
    #[TestWith([false, FreezeReassessmentDecision::Wait], 'window revoked while publication is waiting')]
    public function testClosingTheWindowPreservesOnlyPublishedDebt(bool $witnessed, FreezeReassessmentDecision $decision): void
    {
        $slave = 'window-reader';
        $this->network->addNode($slave, NodeRole::Slave);
        $this->registerIndex($slave);
        $sink = $this->createMock(ClientSignalSink::class);
        $effects = [];
        $released = $decision === FreezeReassessmentDecision::Release;
        $sink->expects(self::exactly((int)$released))->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order) use (&$effects): Generator {
                yield;
                $effects[] = $order;
                return ConnectionOrderResult::Applied;
            },
        );
        $this->network->within($slave, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        if ($witnessed) {
            $link = $this->network->link('a', $slave);
            $this->network->run();
            $link->cut();
            $this->network->run();
            $this->network->outlast('a', $slave);
        } else {
            $this->network->within('a', static function () use ($slave): void {
                Hilos::$cluster->registry()->mergeMembership(NodeIdentity::of($slave, 'Window reader', NodeRole::Slave, []), microtime(true));
            });
        }

        $checks = 0;
        $wake = null;
        $permission = new FreezeWindowReassessment(
            static function () use (&$decision, &$checks): FreezeReassessmentDecision {
                ++$checks;
                return $decision;
            },
            static function (Closure $resume) use (&$wake): void {
                self::assertNull($wake);
                $wake = $resume;
            },
        );
        $key = 'verifier-tab';
        $this->issueReassessment($key, $permission);
        self::assertSame(1, $checks);
        self::assertSame([], $effects);
        $decision = FreezeReassessmentDecision::Revoke;
        if (!$released) {
            self::assertNotNull($wake);
            $this->network->within('a', $wake);
        }

        $replacement = $this->network->link('a', $slave);
        $this->network->run();
        $publications = $this->publications($replacement);
        self::assertSame($released ? 1 : 2, $checks);
        self::assertCount($released ? 2 : 1, $publications);
        self::assertEquals($effects, $publications[0]->picture->orders);
        if ($released) {
            self::assertTrue($publications[0]->frameDelivery()->carriesAfter());
            self::assertSame([$key], array_column($effects, 'acceptKey'));
            self::assertSame($this->network->server($slave)->localStart(), $effects[0]->toStart);
            self::assertSame([$effects[0]->id], $publications[1]->change->removeOrders);
        }
    }

    #[TestWith([false], 'only the version advances')]
    #[TestWith([true], 'an ordinary order also takes the next id')]
    public function testAVisitingWindowOrderUsesCurrentCountersWithItsOriginalBody(bool $issueAnotherOrder): void
    {
        $pipe = $this->network->link('a', 'b');
        $this->network->run();
        if ($issueAnotherOrder) {
            for ($id = 1; $id <= 8; ++$id) {
                $this->issueReassessment("ordinary-{$id}");
            }
            $this->network->run();
        }
        $release = false;
        $resume = null;
        $permission = new FreezeWindowReassessment(
            static function () use (&$release): FreezeReassessmentDecision {
                return $release ? FreezeReassessmentDecision::Release : FreezeReassessmentDecision::Wait;
            },
            static function (Closure $wake) use (&$resume): void {
                $resume = $wake;
            },
        );
        $key = 'tab-"/ż';
        $this->issueReassessment($key, $permission);
        self::assertNotNull($resume);
        self::assertCount($issueAnotherOrder ? 9 : 1, $this->publications($pipe));
        if ($issueAnotherOrder) {
            $this->issueReassessment('ordinary');
        }
        for ($count = 1; $count <= 8; ++$count) {
            $this->announce(["tab-{$count}"]);
        }
        $this->network->run();
        $previous = $this->publications($pipe);
        $version = $previous[array_key_last($previous)]->version;
        $release = true;
        $this->network->within('a', $resume);
        $this->network->run();
        $after = $this->publications($pipe);
        self::assertCount(count($previous) + 1, $after);
        $issued = $after[array_key_last($after)];
        self::assertSame($version + 1, $issued->version);
        self::assertCount(1, $issued->change->putOrders);
        $order = $issued->change->putOrders[0];
        self::assertSame($issueAnotherOrder ? 10 : 1, $order->id);
        self::assertSame($key, $order->acceptKey);
    }

    public function testTheWindowVisitKeepsTheCapturedMembershipWhileTheRegistryChanges(): void
    {
        $type = SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS;
        $signal = new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType($type), new SignalName($type),
            new PageAccessReassessConnectionsSignalData(['verifier-tab']),
        );
        $this->network->within('a', function () use ($signal): void {
            $registry = Hilos::$cluster->registry();
            $known = 'known-slave';
            $late = 'late-master';
            $registry->recordPeer(NodeIdentity::of($known, 'Known slave', NodeRole::Slave, []), microtime(true));
            $checks = 0;
            $visits = $this->network->server('a')->pageAccessReassessDelivery($signal, static function () use (&$checks): bool {
                ++$checks;
                return true;
            });
            $visits->next();
            self::assertGreaterThan(0, $visits->current());
            self::assertSame(0, $checks);
            $registry->markOffline($known, microtime(true));
            $registry->recordPeer(NodeIdentity::of($late, 'Late master', NodeRole::Master, []), microtime(true));
            while ($visits->valid()) {
                $visits->next();
            }
            self::assertSame(1, $checks);
        });
        $this->network->addNode('known-slave', NodeRole::Slave);
        $this->registerIndex('known-slave');
        $pipe = $this->network->link('a', 'known-slave');
        $this->network->run();
        $orders = $this->publications($pipe)[0]->picture->orders;
        self::assertSame(['known-slave'], array_column($orders, 'to'));
    }

    public function testAReassessmentOutcomeLostOnTheWireRemainsInTheNextSnapshot(): void
    {
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects($this->once())->method('applyConnectionOrder')->willReturnCallback(
            static function (): Generator {
                yield;
                return ConnectionOrderResult::Applied;
            },
        );
        $this->network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
        $first = $this->network->link('a', 'b');
        $this->network->run();
        $first->hold('b');
        $this->network->within('a', fn () => $this->network->server('a')->broadcastPageAccessReassess(new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_USER),
            new SignalName(SignalTypeConstants::PAGE_ACCESS_REASSESS_USER),
            new PageAccessReassessUserSignalData(41),
        )));
        $this->network->run();
        $orders = $this->publications($first)[1]->change->putOrders;
        $first->cut();
        $this->network->run();
        $this->network->outlast('a', 'b');
        $next = $this->network->link('a', 'b');
        $this->network->run();

        $fromA = $this->publications($next);
        $fromB = $this->publications($next, 'b');
        self::assertEquals($orders, $fromA[0]->picture->orders);
        self::assertSame(array_column($orders, 'id'), array_column($fromB[0]->picture->applied, 'id'));
        self::assertSame(array_column($orders, 'id'), $fromA[1]->change->removeOrders);
        self::assertEquals($fromB[0]->picture->applied, $fromB[1]->change->removeApplied);
    }

    private function issueGroupLeave(string $key, int $through): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->broadcastGroupLeaveAll([$key], $through));
    }

    private function registerGroupSink(string $node, SubscriptionRegistry $registry, int $expectedApplies): void
    {
        $start = $this->network->server($node)->localStart();
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::exactly($expectedApplies))->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order, ConnectionsApplied $identity) use ($registry, $node, $start): Generator {
                yield;
                self::assertSame($node, $order->to);
                self::assertSame($start, $order->toStart);
                self::assertSame('a', $identity->originNodeId);
                self::assertSame(ConnectionsOrderKind::LeaveGroups, $order->kind);
                self::assertNotNull($order->acceptKey);
                self::assertNotNull($order->throughMembershipGeneration);
                $registry->unsubscribeFromAllGroups($order->acceptKey, $order->throughMembershipGeneration);
                return ConnectionOrderResult::Applied;
            },
        );
        $this->network->within($node, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
    }

    /**
     * @param string $key Original tab named by the reassessment
     * @param ?FreezeWindowReassessment $permission Authority when this is a window visit
     */
    private function issueReassessment(string $key, ?FreezeWindowReassessment $permission = null): void
    {
        $type = SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS;
        $signal = new SignalDTO(
            new SignalSource(SignalSource::DAEMON), new SignalType($type), new SignalName($type),
            new PageAccessReassessConnectionsSignalData([$key]),
        );
        $this->network->within('a', function () use ($signal, $permission): void {
            foreach ($this->network->server('a')->pageAccessReassessDelivery($signal, $permission) as $_) {
            }
        });
    }

    private function issueClose(string $key): void
    {
        $this->network->within('a', fn () => $this->network->server('a')->broadcastConnectionDrop([$key]));
    }

    private function expectPageRelease(ConnectionsOrder $expected, ConnectionsApplied $receipt): void
    {
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order, ConnectionsApplied $identity, Closure $current) use ($expected, $receipt): Generator {
                yield;
                self::assertEquals($expected, $order);
                self::assertEquals($receipt, $identity);
                self::assertTrue($current());
                return ConnectionOrderResult::Applied;
            },
        );
        $this->network->within($expected->to, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
    }

    private function expectClose(string $node, string $key, bool $deferFirst = false): void
    {
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::exactly($deferFirst ? 2 : 1))->method('applyConnectionOrder')->willReturnCallback(
            static function (ConnectionsOrder $order, ConnectionsApplied $identity) use ($node, $key, &$deferFirst): Generator {
                yield;
                self::assertSame($node, $order->to);
                self::assertSame($key, $order->acceptKey);
                self::assertSame('a', $identity->originNodeId);
                if ($deferFirst) {
                    $deferFirst = false;
                    return ConnectionOrderResult::Deferred;
                }
                return ConnectionOrderResult::Closed;
            },
        );
        $this->network->within($node, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
    }

    private function expectNoClose(string $node): void
    {
        $sink = $this->createMock(ClientSignalSink::class);
        $sink->expects(self::never())->method('applyConnectionOrder');
        $this->network->within($node, static fn () => Hilos::$cluster->registerClientSignalSink($sink));
    }

    /** @param list<string> $keys Current observed sockets on a */
    private function announce(array $keys): void
    {
        $this->network->within('a', function () use ($keys): void {
            $delta = $this->local->diffLocal($keys);
            $this->network->server('a')->broadcastConnectionsDelta($delta['opened'], $delta['closed']);
        });
    }

    /**
     * @param string $node Node owning its local index
     * @return ClusterClientLocation Index used by this node
     */
    private function registerIndex(string $node): ClusterClientLocation
    {
        $index = new ClusterClientLocation($node);
        $this->network->within($node, static fn () => Hilos::$cluster->registerClientConnections($index));
        return $index;
    }

    /**
     * @param ScriptedPeerPipe $pipe Connection that carried the publications
     * @param string $from Publisher of the frames
     * @return list<PeerTopicSnapshotDTO|PeerTopicChangeDTO> Browser connection publications in wire order
     */
    private function publications(ScriptedPeerPipe $pipe, string $from = 'a'): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames($from)),
            static fn (PeerDTO $frame): bool => ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::BrowserConnections));
    }
}
