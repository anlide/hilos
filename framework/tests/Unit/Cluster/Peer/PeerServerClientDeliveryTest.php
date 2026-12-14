<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClientSignalSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerClientFanoutDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerCommandReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerHelloDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\PeerPageAdmission;
use Hilos\Cluster\Peer\PeerProtocol;
use Hilos\Cluster\Peer\PeerSendAdmission;
use Hilos\Cluster\Peer\Session\PeerFrameReply;
use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementRecovery;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\AgentDeliveryOutcome;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\PeerActionRequestSource;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessSessionSignalData;
use Hilos\Core\Page\DTO\PageAccessReassessUserSignalData;
use Hilos\Core\Page\DTO\PageResubscribeSignalData;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestManager;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestWorkerServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionMethod;
use RuntimeException;
use Socket;

/**
 * The peer server's browser-facing half: offering this node's connections, taking in another
 * node's, and executing a signal forwarded to a browser here (HIL-668).
 *
 * The offer rides the handshake for the reason the RT hand-over does
 * ({@see PeerServerRtHandOverTest}): membership is the wrong cue, because on a mesh of three a
 * node is a member from the moment a peer mentions it — well before this node holds any link
 * to reach it with — and the handshake that finally opens the link changes no membership, so
 * nothing would ever ask again. Two nodes would then sit forever unable to answer each other's
 * browsers, which is the very defect this ticket exists to close.
 *
 * The receiving side is pinned here too, and its load-bearing property is that it STOPS: a
 * received announcement is applied and never passed on. Phase-1 of this cluster died on a
 * gossip echo, and every frame added since has had to be structurally incapable of one.
 */
final class PeerServerClientDeliveryTest extends TestCase
{
    /** @var ?EnvAccessor Previous env accessor to restore after the case */
    private ?EnvAccessor $previousEnv = null;

    /** @var ?ClusterContext Previous cluster context to restore after the case */
    private ?ClusterContext $previousCluster = null;

    /** @var list<Socket> Dummy sockets kept alive for the links under test */
    private array $sockets = [];
    /** @var list<PeerLink> Session fixtures whose predecessors may already have closed */
    private array $sessionLinks = [];

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;

        Hilos::$env = new EnvAccessor();
        putenv('SOCKET_READ_BUFFER_SIZE=65536');
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');

        Hilos::$cluster = new ClusterContext();
    }

    protected function tearDown(): void
    {
        foreach ($this->sessionLinks as $link) {
            $link->close();
        }
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }

        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        foreach (['SOCKET_READ_BUFFER_SIZE', 'CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE'] as $key) {
            putenv($key);
        }

        parent::tearDown();
    }

    public function testACompletedHandshakeAsksTheDaemonToRecoverPageHandoffs(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onHandshakeComplete($this->makeLink($server), NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []));

        $this->assertSame(['node-b'], $sink->recoveredFor);
    }

    /**
     * The second handshake with a peer already in the registry — a reconnect, or the third node
     * this one had only heard about. It merges no membership change, so an offer waiting on that
     * change would never run, so recovery follows the handshake.
     */
    public function testAHandshakeWithAKnownPeerStillRecoversPageHandoffs(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();
        $link = $this->makeLink($server);
        $remote = NodeIdentity::of('node-b', 'Node node-b', NodeRole::Master, []);

        $server->onHandshakeComplete($link, $remote);
        $server->onHandshakeComplete($link, $remote);

        $this->assertSame(['node-b', 'node-b'], $sink->recoveredFor);
    }

    public function testAReceivedSnapshotLandsInThisNodesIndex(): void
    {
        $index = $this->registerIndex();
        $server = $this->makeServer();

        $server->onTopicSnapshotReceived(
            $this->makeSessionLink($server),
            new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['ak-1'])),
        );

        $this->assertSame('node-b', $index->nodeFor('ak-1'));
    }

    public function testAReplacementLinkCanHandOverAnEmptyConnectionSet(): void
    {
        $index = $this->registerIndex();
        $server = $this->makeServer();
        $original = $this->makeSessionLink($server);
        $server->onTopicSnapshotReceived($original, new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['ak-1'])));
        self::assertSame('node-b', $index->nodeFor('ak-1'));

        $replacement = $this->makeSessionLink($server, PeerTestStart::RESTARTED);
        $server->onTopicSnapshotReceived($replacement, new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([])));
        self::assertNull($index->nodeFor('ak-1'));
        self::assertSame([], $index->remoteAcceptKeys());
    }

    public function testAReceivedDeltaLandsInThisNodesIndex(): void
    {
        $index = $this->registerIndex();
        $server = $this->makeServer();
        $link = $this->makeSessionLink($server);
        $server->onTopicSnapshotReceived($link, new PeerTopicSnapshotDTO(
            PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['ak-1']),
        ));

        $server->onTopicChangeReceived($link, new PeerTopicChangeDTO(
            PeerTopicName::BrowserConnections, 2, new ConnectionsChange(['ak-2'], ['ak-1']),
        ));

        $this->assertNull($index->nodeFor('ak-1'));
        $this->assertSame('node-b', $index->nodeFor('ak-2'));
    }

    /**
     * A node that never registered an index is one whose daemon is not up yet, or is not a
     * daemon at all. Dropping the frame keeps a frame that arrived early from ending the loop.
     */
    public function testAnAnnouncementWithNoIndexRegisteredIsDropped(): void
    {
        $server = $this->makeServer();

        $server->onTopicSnapshotReceived(
            $this->makeSessionLink($server),
            new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture(['ak-1'])),
        );

        $this->assertNull(Hilos::$cluster->clientConnections());
    }

    /**
     * The forward is executed, not re-routed: the sending node already decided, and deciding
     * again here is how a frame would loop or fan out twice.
     */
    public function testAForwardedClientSignalIsHandedToTheLocalSocket(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientSignalReceived(
            $this->makeLink($server),
            new PeerClientSignalDTO('node-b', 'node-a', 'ak-1', $this->innerSignal()),
        );

        $this->assertSame([['ak-1', 'room_renamed']], $sink->delivered);
    }

    /**
     * @param bool $relay Whether the failed hop releases an action held by a previous owner
     * @param bool $writer Whether the outgoing session still has its writer
     */
    #[TestWith([false, true], 'direct')]
    #[TestWith([true, true], 'relay')]
    #[TestWith([false, false], 'direct without a writer')]
    #[TestWith([true, false], 'relay without a writer')]
    public function testActionPreparationFailureReturnsOneErrorBeforeNumbering(bool $relay, bool $writer): void
    {
        $network = new ScriptedPeerNetwork();
        $browsers = [];
        try {
            $network->addNode('socket', router: new SignalRouter());
            $network->addNode('target');
            $senderNode = $relay ? 'relay' : 'socket';
            if ($relay) {
                $network->addNode('relay', router: new SignalRouter());
                $network->link('socket', 'relay');
            }
            $outgoing = $network->link($senderNode, 'target');
            $network->run();
            $socketMaster = $network->within('socket', static fn () => new DeliveryTestManager());
            $sender = $relay ? $network->within('relay', static fn () => new DeliveryTestManager()) : $socketMaster;
            $network->registerMaster('socket', $socketMaster);
            if ($relay) {
                $network->registerMaster('relay', $sender);
            }
            [$client, $neighbor] = $network->within('socket', function () use ($socketMaster, &$browsers): array {
                $server = new DeliveryTestServer();
                $socketMaster->registerServer($server);
                $socketMaster->registerServer(new DeliveryTestWorkerServer());
                $browsers[] = $this->connectBrowser($server);
                $browsers[] = $this->connectBrowser($server);
                Hilos::$cluster->registerClientSignalSink($socketMaster);
                return [$browsers[0][0], $browsers[1][0]];
            });
            $peer = $network->server($senderNode);
            $outbound = $peer->pageDeliverySession('target');
            self::assertNotNull($outbound);
            if (!$writer) {
                $outgoing->cut();
                $network->run();
                self::assertSame($outbound, $peer->pageDeliverySession('target'));
                self::assertNull($outbound->writer());
            }
            $requestId = 'before-numbering';
            $network->within('socket', static fn () => $client->acceptJson(json_encode([
                'type' => SignalTypeConstants::ACTION,
                'action' => 'allowed',
                'requestId' => $requestId,
            ], JSON_THROW_ON_ERROR)));
            $action = $network->within('socket', static fn () => Hilos::$sr->getNextQueuedSignal());
            self::assertInstanceOf(SignalDTO::class, $action);
            $source = new ActionRequestSource($action->signalSource, refusalAllowed: true);
            if ($relay) {
                $origin = $peer->pageDeliverySession('socket');
                self::assertNotNull($origin);
                $source = new PeerActionRequestSource($action->signalSource, $origin, refusalAllowed: true);
            }
            $signal = new SignalDTO($source, $action->signalType, $action->signalName, $action->data);
            $dispatch = SignalDispatcherFixture::direct($signal);
            if ($relay) {
                $dispatch->release = new ParkedAgentSignal(
                    $signal, 'owner', microtime(true), false, localOnly: true,
                    recovery: new PlacementRecovery(new PlacementId('socket', 1, 1)),
                );
            }
            $position = $outbound->session->nextPosition();
            $packingAttempts = 0;
            $peer->setPeerRefusalFactory(static function (PeerDTO $frame) use ($relay, &$packingAttempts): ?Closure {
                if ($frame instanceof PeerSignalDTO) {
                    self::assertSame($relay, $frame->placementRecoveryRelay);
                    ++$packingAttempts;
                    throw new RuntimeException('Action refusal could not be prepared');
                }
                return null;
            });
            $network->within($senderNode, static function () use ($sender, $peer, $dispatch, $signal, $relay): void {
                $outcome = $sender->deliverSignalAgent(
                    $dispatch, new DeliveryTestWorkerServer(), $peer, new RemoteAgentDestination('target', 'owner'), $signal,
                );
                self::assertSame(AgentDeliveryOutcome::RemoteUnreachable, $outcome);
                $sender->answerSignalAgentOutcome($dispatch, $signal, $outcome, 'owner', $relay);
                self::dispatchBrowserSignals($sender);
            });
            $network->run();
            $network->within('socket', static fn () => self::dispatchBrowserSignals($socketMaster));
            self::assertSame(1, $packingAttempts);
            self::assertSame($position, $outbound->session->nextPosition());
            self::assertSame([
                'type' => SignalConstants::ACTION_ERROR,
                'data' => [
                    'action' => 'allowed',
                    'reason' => 'Сейчас это действие недоступно, попробуйте позже',
                    'requestId' => $requestId,
                ],
                'outcome' => 'fail',
                'requestId' => $requestId,
            ], $this->readBrowserActionError($client, $browsers[0][1]));
            $neighbor->write();
            self::assertSame('', (new PlainSocketTransport($browsers[1][1]))->read(4096));
        } finally {
            foreach ($browsers as [$browser, $reader]) {
                $browser->close();
                socket_close($reader);
            }
            $network->close();
        }
    }

    /** Entropy refusal escapes before the action takes a number. */
    public function testActionPreparationPropagatesRandomException(): void
    {
        $peer = $this->makeServer();
        $session = $this->makeSessionLink($peer)->nodeSession()->session;
        $position = $session->nextPosition();
        $failure = new RandomException('Entropy unavailable while preparing action refusal');
        $peer->setPeerRefusalFactory(static function () use ($failure): never {
            throw $failure;
        });
        $signal = new SignalDTO(
            new ActionRequestSource(new SignalSource(SignalSource::WEBSOCKET), refusalAllowed: true),
            new SignalType(SignalTypeConstants::ACTION),
            new SignalName('rename_room'),
            new WebSocketActionSignalDTO('browser', 'rename_room', requestId: 'rename-1'),
        );
        try {
            $peer->sendSignalToNode('node-b', 'owner', null, $signal);
            self::fail('The entropy failure must reach the sender');
        } catch (RandomException $raised) {
            self::assertSame($failure, $raised);
        }
        self::assertSame($position, $session->nextPosition());
    }

    /** A page opening and its outcome keep their admission across a peer link resume. */
    public function testPageAdmissionTravelsWithTheAuthenticatedSessionAtEachEnd(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a');
            $network->addNode('b');
            $pipe = $network->link('a', 'b');
            $network->run();
            $socketPeer = $network->server('a');
            $servingPeer = $network->server('b');
            $outbound = new PeerPageAdmission('opening-1', $socketPeer->pageDeliverySession('b'));
            $inboundSession = $servingPeer->pageDeliverySession('a');
            $request = new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                new SignalName('products'), new WebSocketPageSubscribeSignalDTO('viewer', 'products', deliveryId: 'request-1'),
            );
            $control = new SignalDTO(
                new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::WS_USER),
                new SignalName(SignalConstants::PAGE_RESUBSCRIBE),
                new WebSocketSignalData(new PageResubscribeSignalData('products', []), targetAcceptKey: 'viewer'),
            );
            $inbound = null;
            $agent = $this->createMock(AgentSignalSink::class);
            $agent->expects(self::once())->method('deliverSignalToAgent')->with(
                'products_agent',
                null,
                self::equalTo($request),
                false,
                false,
                null,
                self::callback(static function (?PeerPageAdmission $admission) use (&$inbound): bool {
                    $inbound = $admission;
                    return $admission !== null;
                }),
            );
            $client = $this->createMock(ClientSignalSink::class);
            $client->expects(self::once())->method('deliverSignalToClient')
                ->with('viewer', self::equalTo($control), 'request-1', $outbound->id, self::identicalTo($outbound->session));
            $network->within('a', static fn () => Hilos::$cluster->registerClientSignalSink($client));
            $network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($agent));

            $network->within('a', static fn () => self::assertTrue(
                $socketPeer->sendSignalToNode('b', 'products_agent', null, $request, pageAdmission: $outbound),
            ));
            $network->run();
            $requestLines = array_values(array_filter(
                $pipe->deliveredFrames('a'),
                static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === PeerSignalDTO::MESSAGE_TYPE,
            ));
            self::assertCount(1, $requestLines);
            self::assertInstanceOf(PeerPageAdmission::class, $inbound);
            self::assertSame($outbound->id, $inbound->id);
            self::assertSame($inboundSession, $inbound->session);
            self::assertSame(strlen($requestLines[0]), $inbound->bytes);

            $pipe->cut();
            $network->run();
            $network->link('a', 'b');
            $network->run();
            self::assertSame($outbound->session, $socketPeer->pageDeliverySession('b'));
            self::assertSame($inbound->session, $servingPeer->pageDeliverySession('a'));
            $network->within('b', static fn () => self::assertSame(
                PeerSendAdmission::Accepted,
                $servingPeer->sendPageOutcomeToClientNode('a', 'viewer', $control, 'request-1',
                    new PeerFrameReply(PeerClientSignalDTO::MESSAGE_TYPE, null), static fn (): bool => true, $inbound),
            ));
            $network->run();
        } finally {
            $network->close();
        }
    }

    #[TestWith([SignalDelivery::Confirmed])]
    #[TestWith([SignalDelivery::Unconfirmed])]
    public function testBrowserSignalsUseTheDeclaredSessionNumberingWithoutARequest(SignalDelivery $delivery): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a');
            $network->addNode('b');
            $pipe = $network->link('a', 'b');
            $network->run();
            $offset = count($pipe->deliveredFrames('a'));

            $meta = $delivery === SignalDelivery::Unconfirmed ? [SignalDelivery::META_KEY => $delivery->value] : [];
            $source = new SignalSource(SignalSource::AGENT);
            $name = new SignalName('progress');
            $data = new SignalData(['progress' => 80]);
            $addressed = new SignalDTO($source, new SignalType(SignalTypeConstants::WS_USER), $name,
                new WebSocketSignalData($data, targetAcceptKey: 'viewer'), $meta);
            $fanout = new SignalDTO($source, new SignalType(SignalTypeConstants::WS_ALL), $name, new WebSocketSignalData($data), $meta);

            $sink = $this->createMock(ClientSignalSink::class);
            $sink->expects(self::once())->method('deliverSignalToClient')->with('viewer', self::equalTo($addressed), null);
            $sink->expects(self::once())->method('deliverFanoutToClients')->with('a', self::equalTo($fanout));
            $network->within('b', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
            $network->within('a', static function () use ($network, $addressed, $fanout): void {
                $server = $network->server('a');
                self::assertTrue($server->sendSignalToClientNode('b', 'viewer', $addressed));
                foreach ($server->clientFanoutDelivery($fanout) as $_) {
                }
            });
            $network->run();

            $lines = array_slice($pipe->deliveredFrames('a'), $offset);
            self::assertSame(
                [PeerClientSignalDTO::MESSAGE_TYPE, PeerClientFanoutDTO::MESSAGE_TYPE],
                array_map(ScriptedPeerTransport::frameType(...), $lines),
            );
            foreach ($lines as $line) {
                $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                self::assertArrayNotHasKey(PeerRequestWire::FIELD_REQUEST_ID, $wire);
                self::assertArrayNotHasKey(PeerRequestWire::FIELD_DEADLINE_AT_MS, $wire);
                if ($delivery === SignalDelivery::Unconfirmed) {
                    self::assertArrayNotHasKey(PeerSessionWire::FIELD_SEQUENCE, $wire);
                    self::assertArrayNotHasKey(PeerSessionWire::FIELD_ACKNOWLEDGED, $wire);
                } else {
                    self::assertIsInt($wire[PeerSessionWire::FIELD_SEQUENCE]);
                    self::assertIsInt($wire[PeerSessionWire::FIELD_ACKNOWLEDGED]);
                }
            }
            self::assertNotContains(
                PeerRequestOutcomeDTO::MESSAGE_TYPE,
                array_map(ScriptedPeerTransport::frameType(...), $pipe->deliveredFrames('b')),
            );
        } finally {
            $network->close();
        }
    }

    /**
     * A frame addressed to somebody else is dropped rather than delivered: the accept key it
     * names belongs to another node's socket table, and any key of ours it happened to match
     * would be a different browser entirely.
     */
    public function testAClientSignalAddressedToAnotherNodeIsDropped(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientSignalReceived(
            $this->makeLink($server),
            new PeerClientSignalDTO('node-b', 'node-c', 'ak-1', $this->innerSignal()),
        );

        $this->assertSame([], $sink->delivered);
    }

    /**
     * An HTTP reply forwarded from the node the agent answered on is written here, to the
     * connection this node parked - handed to the sink as it arrived, not routed again.
     */
    public function testAForwardedHttpReplyIsHandedToTheLocalConnection(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onHttpReplyReceived($this->makeLink($server), new PeerHttpReplyDTO('node-b', 'node-a', $this->innerSignal()));

        $this->assertSame(['room_renamed'], $sink->httpReplies);
        $this->assertSame([], $sink->delivered);
    }

    /**
     * A reply addressed to another node names a connection parked in that node's HTTP server;
     * a correlation id here that happened to match it would be somebody else's download.
     */
    public function testAnHttpReplyAddressedToAnotherNodeIsDropped(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onHttpReplyReceived($this->makeLink($server), new PeerHttpReplyDTO('node-b', 'node-c', $this->innerSignal()));

        $this->assertSame([], $sink->httpReplies);
    }

    public function testAForwardedCommandReplyIsHandedToTheLocalConnection(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onCommandReplyReceived($this->makeLink($server), new PeerCommandReplyDTO('node-b', 'node-a', $this->innerSignal()));

        $this->assertSame(['room_renamed'], $sink->commandReplies);
        $this->assertSame([], $sink->delivered);
    }

    public function testACommandReplyAddressedToAnotherNodeIsDropped(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onCommandReplyReceived($this->makeLink($server), new PeerCommandReplyDTO('node-b', 'node-c', $this->innerSignal()));

        $this->assertSame([], $sink->commandReplies);
    }

    /**
     * A fan-out arrives undecided on purpose — the sending node could not know who here is
     * subscribed — so the receiving side is where it is expanded, against this node's own
     * registry and its own sockets.
     */
    public function testAReceivedFanoutIsHandedToThisNodeToExpand(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientFanoutReceived(
            $this->makeLink($server),
            new PeerClientFanoutDTO('node-b', $this->innerSignal()),
        );

        $this->assertSame([['node-b', 'room_renamed']], $sink->fannedOut);
    }

    /**
     * And it is expanded ONLY here: nothing is addressed and nothing is passed on. A receiver
     * that re-broadcast what it took in is the gossip echo phase-1 of this cluster died on, and
     * on a fan-out it would also deliver the signal to every browser more than once.
     */
    public function testAReceivedFanoutIsNotTurnedIntoAnAddressedDelivery(): void
    {
        $sink = $this->registerSink();
        $server = $this->makeServer();

        $server->onClientFanoutReceived(
            $this->makeLink($server),
            new PeerClientFanoutDTO('node-b', $this->innerSignal()),
        );

        $this->assertSame([], $sink->delivered);
    }

    /**
     * @param ConnectionsOrderKind $kind Effect issued through the browser connections topic
     * @param bool $registerLate Whether the local port appears after the order arrives
     */
    #[TestWith([ConnectionsOrderKind::Close, false])]
    #[TestWith([ConnectionsOrderKind::Close, true])]
    #[TestWith([ConnectionsOrderKind::LeaveGroups, false])]
    #[TestWith([ConnectionsOrderKind::LeaveGroups, true])]
    #[TestWith([ConnectionsOrderKind::ReassessConnection, false])]
    #[TestWith([ConnectionsOrderKind::ReassessConnection, true])]
    #[TestWith([ConnectionsOrderKind::ReassessUser, false])]
    #[TestWith([ConnectionsOrderKind::ReassessUser, true])]
    public function testAConnectionOrderCompletesThroughTheLocalSink(ConnectionsOrderKind $kind, bool $registerLate): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $pipe = $this->linkConnectionOrderNodes($network);
            $keys = match ($kind) {
                ConnectionsOrderKind::Close, ConnectionsOrderKind::LeaveGroups => ['ak-1', 'ak-2'],
                ConnectionsOrderKind::ReassessConnection => ['ak-1'],
                ConnectionsOrderKind::ReassessUser => [],
            };
            $received = [];
            $sink = $this->createMock(ClientSignalSink::class);
            $sink->expects($this->exactly(max(1, count($keys))))->method('applyConnectionOrder')->willReturnCallback(
                function (ConnectionsOrder $order, ConnectionsApplied $identity, Closure $isCurrent) use ($kind, &$received): Generator {
                    yield;
                    self::assertTrue($isCurrent());
                    self::assertSame($kind, $order->kind);
                    self::assertSame('issuer', $identity->originNodeId);
                    self::assertSame($order->id, $identity->id);
                    $received[] = $order;
                    return $kind === ConnectionsOrderKind::Close ? ConnectionOrderResult::Closed : ConnectionOrderResult::Applied;
                },
            );
            $register = static fn () => Hilos::$cluster->registerClientSignalSink($sink);
            if (!$registerLate) {
                $network->within('recipient', $register);
            }

            $issuer = $network->server('issuer');
            $network->within('issuer', static fn () => match ($kind) {
                ConnectionsOrderKind::Close => $issuer->broadcastConnectionDrop($keys),
                ConnectionsOrderKind::LeaveGroups => $issuer->broadcastGroupLeaveAll($keys, 3),
                ConnectionsOrderKind::ReassessConnection => $issuer->broadcastPageAccessReassess(new SignalDTO(
                    new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                    new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS), new PageAccessReassessConnectionsSignalData($keys),
                )),
                ConnectionsOrderKind::ReassessUser => $issuer->broadcastPageAccessReassess(new SignalDTO(
                    new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_USER),
                    new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_USER), new PageAccessReassessUserSignalData(41),
                )),
            });
            $network->run();
            if ($registerLate) {
                self::assertSame([], $received);
                self::assertSame([], $this->connectionChanges($pipe, 'recipient'));
                $network->within('recipient', $register);
                $network->run();
            }

            $published = [];
            $removed = [];
            foreach ($this->connectionChanges($pipe, 'issuer') as $change) {
                array_push($published, ...$change->putOrders);
                array_push($removed, ...$change->removeOrders);
            }
            $applied = [];
            foreach ($this->connectionChanges($pipe, 'recipient') as $change) {
                self::assertSame([], $change->putOrders);
                array_push($applied, ...$change->putApplied);
            }
            self::assertEquals($published, $received);
            self::assertSame(array_column($received, 'id'), $removed);
            self::assertEquals(array_map(
                static fn (ConnectionsOrder $order): ConnectionsApplied => new ConnectionsApplied('issuer', $issuer->localStart(), $order->id),
                $received,
            ), $applied);

            $targets = $kind === ConnectionsOrderKind::ReassessUser ? [41] : $keys;
            self::assertSame($targets, array_column($received, $kind === ConnectionsOrderKind::ReassessUser ? 'userId' : 'acceptKey'));
            foreach ($received as $order) {
                self::assertSame('recipient', $order->to);
                self::assertSame($network->server('recipient')->localStart(), $order->toStart);
                self::assertSame($kind === ConnectionsOrderKind::LeaveGroups ? 3 : null, $order->throughMembershipGeneration);
            }
        } finally {
            $network->close();
        }
    }

    /**
     * @param string $type Announcement type supplied to the producer
     * @param SignalDataInterface $data Payload supplied alongside the type
     */
    #[DataProvider('nonPeerReassessments')]
    public function testOnlyByUserAndByConnectionAnnouncementsBecomeOrders(string $type, SignalDataInterface $data): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $pipe = $this->linkConnectionOrderNodes($network);
            $signal = new SignalDTO(new SignalSource(SignalSource::DAEMON), new SignalType($type), new SignalName($type), $data);
            $network->within('issuer', static fn () => $network->server('issuer')->broadcastPageAccessReassess($signal));
            $network->run();

            self::assertSame([], $this->connectionChanges($pipe, 'issuer'));
        } finally {
            $network->close();
        }
    }

    /** @return iterable<string, array{string, SignalDataInterface}> Announcements with no remote criterion */
    public static function nonPeerReassessments(): iterable
    {
        yield 'by session' => [SignalTypeConstants::PAGE_ACCESS_REASSESS_SESSION, new PageAccessReassessSessionSignalData('session-hash')];
        yield 'unrelated' => ['unrelated', new SignalData([])];
        yield 'type and data disagree' => [SignalTypeConstants::PAGE_ACCESS_REASSESS_USER, new SignalData(['userId' => 41])];
    }

    /**
     * @param ScriptedPeerNetwork $network Network owned by the scenario
     * @return ScriptedPeerPipe Exact link carrying the orders and receipts
     */
    private function linkConnectionOrderNodes(ScriptedPeerNetwork $network): ScriptedPeerPipe
    {
        foreach (['issuer', 'recipient'] as $node) {
            $network->addNode($node);
            $network->within($node, static function () use ($network, $node): void {
                Hilos::$cluster->registerClientConnections(new ClusterClientLocation($node));
                Hilos::$cluster->registerPeerSessionInspector($network->server($node));
            });
        }
        $pipe = $network->link('issuer', 'recipient');
        $network->run();
        return $pipe;
    }

    /**
     * @param ScriptedPeerPipe $pipe Connected scripted peers
     * @param string $publisher Node whose publications to read
     * @return list<ConnectionsChange> Browser connections deltas delivered by the publisher
     */
    private function connectionChanges(ScriptedPeerPipe $pipe, string $publisher): array
    {
        $changes = [];
        foreach ($pipe->deliveredFrames($publisher) as $line) {
            $frame = PeerDTO::fromWire($line);
            if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange) {
                $changes[] = $frame->change;
            }
        }

        return $changes;
    }

    /**
     * Builds the application signal a forwarded frame carries.
     *
     * @return SignalDTO One signal an agent would answer a browser with
     */
    private function innerSignal(): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType('ws_user'),
            new SignalName('room_renamed'),
            new SignalData(['room' => 'Ada']),
        );
    }

    /**
     * @param DeliveryTestServer $server Source browser's socket server
     * @return array{DeliveryTestClient, Socket} Browser fixture and its physical read end
     */
    private function connectBrowser(DeliveryTestServer $server): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[1]);
        $client = new DeliveryTestClient($pair[0]);
        $server->attach($client);
        return [$client, $pair[1]];
    }

    /** @param DaemonManager $master Master completing its own addressed signal work */
    private static function dispatchBrowserSignals(DaemonManager $master): void
    {
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch');
        do {
            $dispatch->invoke($master);
        } while ($runnable->invoke($master));
    }

    /**
     * @param DeliveryTestClient $client Source browser with one correlated refusal ready to write
     * @param Socket $reader Physical read end of that browser
     * @return array<string, mixed> The sole text frame sent to this browser
     */
    private function readBrowserActionError(DeliveryTestClient $client, Socket $reader): array
    {
        $client->write();
        $bytes = (new PlainSocketTransport($reader))->read(4096);
        self::assertIsString($bytes);
        self::assertGreaterThanOrEqual(4, strlen($bytes));
        self::assertSame("\x81\x7e", substr($bytes, 0, 2));
        $length = unpack('n', substr($bytes, 2, 2))[1];
        self::assertSame(4 + $length, strlen($bytes));
        return json_decode(substr($bytes, 4), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Registers a stand-in for the daemon's client seam and hands it back.
     *
     * @return ClientSignalSink Sink recording the nodes it was asked to hand connections to
     */
    private function registerSink(): ClientSignalSink
    {
        $sink = new class implements ClientSignalSink {
            /** @var list<string> Nodes this one was asked to hand its connections to */
            public array $recoveredFor = [];

            /** @var list<array{0: string, 1: string}> Accept key and signal name of each delivery, in order */
            public array $delivered = [];

            /** @var list<array{0: string, 1: string}> Origin node and signal name of each fan-out, in order */
            public array $fannedOut = [];

            /** @var list<string> Signal name of each HTTP reply written here, in order */
            public array $httpReplies = [];

            /** @var list<string> Signal name of each command reply written here, in order */
            public array $commandReplies = [];

            /**
             * @param string $acceptKey Accept key of the connection to deliver to
             * @param SignalDTO $signal Signal to write to that connection
             */
            public function deliverSignalToClient(
                string $acceptKey,
                SignalDTO $signal,
                ?string $pageRecoveryDeliveryId = null,
                ?string $pageAdmissionId = null,
                ?PeerNodeSession $sender = null,
                ?string $pageMirrorGeneration = null,
            ): void
            {
                $this->delivered[] = [$acceptKey, $signal->signalName->getName()];
            }

            /**
             * @param string $originNodeId Id of the node the fan-out started on
             * @param SignalDTO $signal Signal to expand against this node's subscriptions
             */
            public function deliverFanoutToClients(string $originNodeId, SignalDTO $signal): void
            {
                $this->fannedOut[] = [$originNodeId, $signal->signalName->getName()];
            }

            /**
             * @param SignalDTO $signal HTTP_REPLY signal to write
             */
            public function deliverHttpReply(SignalDTO $signal): void
            {
                $this->httpReplies[] = $signal->signalName->getName();
            }

            /** @param SignalDTO $signal COMMAND_REPLY signal to write */
            public function deliverCommandReply(SignalDTO $signal): void
            {
                $this->commandReplies[] = $signal->signalName->getName();
            }

            /**
             * @param ConnectionsOrder $order Order addressed to the local daemon
             * @param ConnectionsApplied $identity Identity assigned by the publisher
             * @param Closure(): bool $isCurrent Whether the order is still pending
             * @return Generator<int, void, mixed, ConnectionOrderResult> Result from this sink without an order handler
             */
            public function applyConnectionOrder(
                ConnectionsOrder $order, ConnectionsApplied $identity, Closure $isCurrent,
            ): Generator {
                yield from [];
                return ConnectionOrderResult::Deferred;
            }

            /**
             * @param string $nodeId Node this one can now reach
             */
            public function recoverPeerPageHandoffs(string $nodeId): void
            {
                $this->recoveredFor[] = $nodeId;
            }

            /**
             * @param string $nodeId Peer whose browser connection picture changed
             * @param list<string> $closed Connections explicitly closed by it
             */
            public function retirePeerPageReturns(PeerNodeSession $session): void
            {
            }

            public function recoverPeerPageReturns(string $nodeId, array $closed = []): void
            {
            }
        };
        Hilos::$cluster->registerClientConnections(new ClusterClientLocation('node-a'));
        Hilos::$cluster->registerClientSignalSink($sink);

        return $sink;
    }

    /**
     * Registers this node's connection index and hands it back.
     *
     * @return ClusterClientLocation Index the received announcements are applied to
     */
    private function registerIndex(): ClusterClientLocation
    {
        $index = new ClusterClientLocation('node-a');
        Hilos::$cluster->registerClientConnections($index);

        return $index;
    }

    /**
     * @return PeerServer Peer server of this node, listening on nothing
     */
    private function makeServer(): PeerServer
    {
        return new PeerServer(
            '127.0.0.1',
            0,
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            [],
            PeerTestTls::unread(),
            PeerTestMarkers::shared(),
        );
    }

    /**
     * @param PeerServer $server Server the link belongs to
     * @return PeerLink Link over a bare socket, enough for the frame hand-off
     */
    private function makeLink(PeerServer $server): PeerLink
    {
        $socket = $this->makeSocket();

        return new PeerLink(
            $socket,
            $server,
            NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            dialer: false,
            transport: new PlainSocketTransport($socket),
        );
    }

    /**
     * @param PeerServer $server Server accepting the link
     * @param string $start Remote startup declared on the handshake
     * @return PeerLink Current session writer
     */
    private function makeSessionLink(PeerServer $server, string $start = PeerTestStart::SAME): PeerLink
    {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertInstanceOf(Socket::class, $socket);
        $link = new PeerLink(
            $socket, $server, NodeIdentity::of('node-a', 'Node node-a', NodeRole::Master, []),
            dialer: false, transport: new NamedPeerTestTransport($socket, 'node-b'),
        );
        $this->sessionLinks[] = $link;
        new ReflectionMethod(PeerServer::class, 'addClient')->invoke($server, $link);
        new ReflectionMethod(PeerServer::class, 'attachClient')->invoke($server, $link);
        new ReflectionMethod(PeerLink::class, 'onHello')->invoke($link, new PeerHelloDTO(
            PeerProtocol::VERSION, 'node-b', 'Node node-b', NodeRole::Master, [], PeerTestMarkers::onWire(), $start, PeerTestLimits::onWire(), null,
        ));

        return $link;
    }

    /**
     * Creates a bare socket that satisfies the link constructor without any I/O.
     *
     * @return Socket Unconnected socket kept alive for the case's lifetime
     */
    private function makeSocket(): Socket
    {
        $socket = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->assertNotFalse($socket);
        $this->sockets[] = $socket;

        return $socket;
    }
}
