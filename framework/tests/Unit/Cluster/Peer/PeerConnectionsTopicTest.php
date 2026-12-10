<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\FreezePicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\DeliveryClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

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
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[0]);
        self::assertEquals(new PeerTopicSnapshotDTO(PeerTopicName::Freeze, 1, new FreezePicture(null, null)), $frames[1]);
        self::assertInstanceOf(PeerTopicChangeDTO::class, $frames[2]);
        self::assertSame($frames[0]->version + 1, $frames[2]->version);
        self::assertEquals(new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, $version, new ConnectionsPicture($keys)), $frames[3]);
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frames[4]);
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
     * @param ScriptedPeerPipe $pipe Connection that carried the publications from a
     * @return list<PeerTopicSnapshotDTO|PeerTopicChangeDTO> Browser connection publications in wire order
     */
    private function publications(ScriptedPeerPipe $pipe): array
    {
        return array_values(array_filter(array_map(PeerDTO::fromWire(...), $pipe->deliveredFrames('a')),
            static fn (PeerDTO $frame): bool => ($frame instanceof PeerTopicSnapshotDTO || $frame instanceof PeerTopicChangeDTO)
                && $frame->topic === PeerTopicName::BrowserConnections));
    }
}
