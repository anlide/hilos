<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Generator;
use Hilos\API\Router\HttpRouter;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Socket\AbstractSocket;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Tests\Unit\GroupAuthorityConsumer;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestAgentManager;
use ReflectionClass;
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
use Hilos\Cluster\Peer\Topic\ConnectionsGroupOperation;
use Hilos\Cluster\Peer\Topic\ConnectionsGroupRequest;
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
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Core\Daemon\ActionRequestSource;
use Hilos\Core\Daemon\AgentDeliveryOutcome;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\PeerActionRequestSource;
use Hilos\Core\Daemon\PeerPageOpening;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Execution\ExecutionContext;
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
use Hilos\Core\Router\SubscriptionRegistry;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Tests\Unit\BindUserGroupsRtContext;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestManager;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestServer;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestWorkerServer;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionMethod;
use ReflectionProperty;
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
    public function testWorkerGroupAttemptsWaitForRtAndRecheckTheGenerationBeforeReturning(): void
    {
        $network = new ScriptedPeerNetwork();
        $rt = new BindUserGroupsRtContext();
        $owner = 'ipc-group-generation';
        $browserReader = null;
        $link = $ipc = null;
        try {
            $network->addNode('local', router: new SignalRouter(), rt: $rt);
            $network->within('local', function () use ($rt, $owner, &$browserReader, &$link, &$ipc): void {
                $rt->configure();
                $daemon = new DeliveryTestManager();
                new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, new EventLoop());
                $server = new DeliveryTestServer();
                $daemon->registerServer($server);
                [$browser, $browserReader] = $this->connectBrowser($server);
                $key = $browser->acceptKey;
                RtTruthSourceRegistry::register(BindUserGroupsRtContext::connections, TruthSourceKeys::all(), $owner);
                $workerServer = new DeliveryTestWorkerServer();
                $daemon->registerServer($workerServer);
                [$worker, $link, $ipc] = $this->groupWorkerIpc($workerServer);
                $results = [];
                $joinIdentities = [];
                $complete = static function (GroupOperationResultDTO $result) use (&$results, &$joinIdentities): void {
                    $results[] = $result->groupResult;
                    $joinIdentities[] = $result->groupOperationId;
                };
                $current = static fn (): bool => true;
                $daemon->rtCopyConfirmation()->awaitPeers(true);
                $join = new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 0, 'cart:a', [], 'cart');
                self::assertNotNull($worker->requestSocketGroupOperation($key, $join, $current, $complete));
                self::moveGroupRequests($ipc, $link);
                self::assertFalse($link->hasPendingWrite());
                self::assertNull(Hilos::$sr->groupSubscriptionName($key, 'cart'));

                $daemon->rtCopyConfirmation()->awaitPeers(false);
                $daemon->noteSignalWorkerFact(null);
                self::assertFalse($link->hasPendingWrite(), 'The socket is live while its row is still being registered');
                self::assertNull(Hilos::$sr->groupSubscriptionName($key, 'cart'));

                $daemon->rtCopyConfirmation()->awaitPeers(true);
                ExecutionContext::setCurrentAgentId($owner);
                try {
                    $rt->connectionsRegistry()->actions->register($key, null);
                } finally {
                    ExecutionContext::setCurrentAgentId(null);
                }
                $daemon->noteSignalWorkerFact(null);
                self::assertFalse($link->hasPendingWrite(), 'A local row cannot certify membership during RT restoration');
                self::assertNull(Hilos::$sr->groupSubscriptionName($key, 'cart'));

                $daemon->rtCopyConfirmation()->awaitPeers(false);
                $daemon->noteSignalWorkerFact(null);
                self::assertTrue($link->hasPendingWrite());
                self::assertSame('cart:a', Hilos::$sr->groupSubscriptionName($key, 'cart'));
                self::consumeGroupResults($worker, $link, $ipc);
                self::assertSame([ConnectionOrderResult::Applied], $results);
                self::assertNotNull($joinIdentities[0]);
                $target = $server->clientTarget($key);
                self::assertNotNull($target);
                self::assertNotNull(Hilos::$sr->confirmedGroupDestination($target, 'cart:a', 0, $joinIdentities[0]));

                $compare = new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 0, 'cart:a', family: 'cart');
                self::assertNotNull($worker->requestSocketGroupOperation($key, $compare, $current, $complete));
                self::moveGroupRequests($ipc, $link);
                self::assertTrue($link->hasPendingWrite());

                ExecutionContext::setCurrentAgentId($owner);
                try {
                    $rt->connectionsRegistry()[$key]->actions->bindUser(null, resetMemberships: true);
                } finally {
                    ExecutionContext::setCurrentAgentId(null);
                }
                $daemon->noteSignalWorkerFact(null);
                $next = new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 1, 'cart:b', [], 'cart');
                self::assertNotNull($worker->requestSocketGroupOperation($key, $next, $current, $complete));
                self::moveGroupRequests($ipc, $link);
                self::assertSame(1, self::consumeGroupResults($worker, $link, $ipc));
                self::assertSame([ConnectionOrderResult::Applied, ConnectionOrderResult::Applied], $results);
                self::assertNotSame($joinIdentities[0], $joinIdentities[1]);
                self::assertNull(Hilos::$sr->confirmedGroupDestination($target, 'cart:a', 0, $joinIdentities[0]));
                self::assertNotNull(Hilos::$sr->confirmedGroupDestination($target, 'cart:b', 1, $joinIdentities[1]));
                $daemon->requestSocketGroupLeave($key, 0);
                self::assertSame('cart:b', Hilos::$sr->groupSubscriptionName($key, 'cart'));
                $link->close();
                self::assertSame('cart:b', Hilos::$sr->groupSubscriptionName($key, 'cart'));
            });
        } finally {
            $link?->close();
            $ipc?->close();
            if ($browserReader instanceof Socket) {
                socket_close($browserReader);
            }
            RtTruthSourceRegistry::unregisterAgent($owner);
            $network->close();
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplayedGroupOutcomeUsesOnlyTheOriginalWorkerIpc(bool $replaceWorker): void
    {
        $network = new ScriptedPeerNetwork();
        $link = $ipc = $nextLink = $nextIpc = null;
        try {
            $network->addNode('issuer', router: new SignalRouter());
            $network->addNode('socket');
            foreach (['issuer', 'socket'] as $node) {
                $network->within($node, static fn () => Hilos::$cluster->registerClientConnections(new ClusterClientLocation($node)));
            }
            $sink = $this->createMock(ClientSignalSink::class);
            $sink->expects(self::once())->method('applyConnectionOrder')->willReturnCallback(static function (): Generator {
                yield from [];
                return ConnectionOrderResult::Empty;
            });
            $network->within('socket', static fn () => Hilos::$cluster->registerClientSignalSink($sink));
            $peer = $network->link('issuer', 'socket');
            $network->run();

            $workerServer = new DeliveryTestWorkerServer();
            $network->within('issuer', function () use ($network, $workerServer, &$worker, &$link, &$ipc): void {
                $daemon = new DeliveryTestManager();
                new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($daemon, new EventLoop());
                // The scripted network drives its peer server. Only the worker link belongs to this loop.
                new ReflectionProperty(DaemonManager::class, 'servers')->setValue($daemon, [$network->server('issuer')]);
                $daemon->registerServer($workerServer);
                [$worker, $link, $ipc] = $this->groupWorkerIpc($workerServer);
            });

            $key = ClusterAcceptKey::compose('socket', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH));
            $results = [];
            $peer->hold('socket');
            $network->within('issuer', static function () use ($worker, $link, $ipc, $key, &$results): void {
                $operation = new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 2, family: 'cart');
                self::assertNotNull($worker->requestSocketGroupOperation(
                    $key, $operation, static fn (): bool => true,
                    static function (GroupOperationResultDTO $result) use (&$results): void {
                        $results[] = $result->groupResult;
                    },
                ));
                self::moveGroupRequests($ipc, $link);
            });
            $network->run();
            self::assertFalse($link->hasPendingWrite());
            $issued = array_map(PeerDTO::fromWire(...), $peer->deliveredFrames('issuer'));
            self::assertTrue(array_any($issued, static fn (PeerDTO $frame): bool =>
                $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::BrowserConnections && $frame->change->putOrders !== []),
            );
            self::assertStringContainsString('putApplied', $peer->dialerEnd()->heldInput());

            if ($replaceWorker) {
                $network->within('issuer', function () use ($link, $ipc, $workerServer, &$nextLink, &$nextIpc): void {
                    $workerServer->dropClient($link);
                    $ipc->close();
                    [, $nextLink, $nextIpc] = $this->groupWorkerIpc($workerServer);
                    self::assertSame($nextLink, $workerServer->findWorkerClientById($link->getWorkerIndex()));
                });
            }

            $replacement = $network->link('issuer', 'socket');
            $replacement->dialerEnd()->onReadBatch = static function () use ($replacement): void {
                $replacement->hold('socket');
            };
            $network->run();
            $replacement->dialerEnd()->onReadBatch = null;
            $replacement->release('socket');
            $network->settleResumeBeforeOldClose($replacement, 'issuer', 'socket');
            $network->run();
            $publications = array_map(PeerDTO::fromWire(...), $replacement->deliveredFrames('socket'));
            self::assertTrue(array_any($publications, static fn (PeerDTO $frame): bool =>
                $frame instanceof PeerTopicChangeDTO && $frame->topic === PeerTopicName::BrowserConnections && $frame->change->putApplied !== []),
            );
            $network->within('issuer', static function () use ($replaceWorker, $nextLink, $worker, $link, $ipc, &$results): void {
                if ($replaceWorker) {
                    self::assertFalse($link->hasPendingWrite());
                    self::assertFalse($nextLink->hasPendingWrite());
                    self::assertSame([], $results);
                } else {
                    self::assertSame(1, self::consumeGroupResults($worker, $link, $ipc));
                    self::assertSame([ConnectionOrderResult::Empty], $results);
                }
            });
        } finally {
            $link?->close();
            $ipc?->close();
            $nextLink?->close();
            $nextIpc?->close();
            $network->close();
        }
    }

    /**
     * @param DeliveryTestWorkerServer $server Server managing the master side of the channel
     * @return array{WorkerManager, WorkerClient, WorkerDaemonClient} Worker and its two live IPC endpoints
     */
    private function groupWorkerIpc(DeliveryTestWorkerServer $server): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $link = new WorkerClient($pair[0], new DeliveryTestAgentManager(), $server);
        $link->setWorkerIndex(1);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($link, true);
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($server, $link);
        $ipc = new WorkerDaemonClient();
        new ReflectionProperty(AbstractSocket::class, 'socket')->setValue($ipc, $pair[1]);
        new ReflectionProperty(WorkerDaemonClient::class, 'state')->setValue($ipc, DaemonConnectionState::CONNECTED);
        $worker = new ReflectionClass(GroupAuthorityConsumer::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($worker, $ipc);
        return [$worker, $link, $ipc];
    }

    /**
     * @param WorkerDaemonClient $ipc Worker sending the requested frame
     * @param WorkerClient $link Master accepting it through the ordinary IPC parser
     */
    private static function moveGroupRequests(WorkerDaemonClient $ipc, WorkerClient $link): void
    {
        $ipc->write();
        $link->read();
    }

    /**
     * @param WorkerManager $worker Original worker consuming the results
     * @param WorkerClient $link Master link writing results
     * @param WorkerDaemonClient $ipc Original receiving daemon connection
     * @return int Complete IPC results handed to the worker
     */
    private static function consumeGroupResults(WorkerManager $worker, WorkerClient $link, WorkerDaemonClient $ipc): int
    {
        while ($link->hasPendingWrite()) {
            $link->write();
        }
        $ipc->read();
        $count = 0;
        while (($frame = $ipc->getNextMessage()) !== null) {
            self::assertInstanceOf(GroupOperationResultDTO::class, $frame);
            $worker->handleDaemonMessage($frame);
            ++$count;
        }
        return $count;
    }

    public function testGroupOrdersUseTheLiveSocketAndConsumeOnlyItsPreparedUpdate(): void
    {
        $network = new ScriptedPeerNetwork();
        $rt = new BindUserGroupsRtContext();
        $router = new SignalRouter();
        $owner = 'group-order-connections';
        $browserReader = null;
        try {
            $network->addNode('issuer');
            $network->addNode('recipient', router: $router, rt: $rt);
            foreach (['issuer', 'recipient'] as $node) {
                $network->within($node, static fn () => Hilos::$cluster->registerClientConnections(new ClusterClientLocation($node)));
            }
            $recipient = $network->server('recipient');
            $server = new DeliveryTestServer();
            [$manager, $client, $browserReader] = $network->within('recipient', function () use ($rt, $server, $owner): array {
                $rt->configure();
                $manager = new DeliveryTestManager();
                new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, new EventLoop());
                $manager->registerServer($server);
                [$client, $reader] = $this->connectBrowser($server);
                RtTruthSourceRegistry::register(BindUserGroupsRtContext::connections, TruthSourceKeys::all(), $owner);
                ExecutionContext::setCurrentAgentId($owner);
                try {
                    $rt->connectionsRegistry()->actions->register($client->acceptKey, null);
                } finally {
                    ExecutionContext::setCurrentAgentId(null);
                }
                $manager->rtCopyConfirmation()->awaitPeers(true);
                Hilos::$cluster->registerClientSignalSink($manager);
                return [$manager, $client, $reader];
            });
            $network->link('issuer', 'recipient');
            $network->run();
            $key = $client->acceptKey;
            $target = $server->clientTarget($key);
            self::assertNotNull($target);
            $registry = new ReflectionProperty(SignalRouter::class, 'subscriptions')->getValue($router);
            self::assertInstanceOf(SubscriptionRegistry::class, $registry);
            $submit = static function (ConnectionsGroupOperation $operation, string $from = 'issuer') use ($network, $key): ConnectionsGroupRequest {
                $request = new ConnectionsGroupRequest($key, $operation);
                $network->within($from, static fn () => $network->server($from)->requestSocketGroupOrder($request));
                $network->run();
                return $request;
            };
            $compare = $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 0, family: 'cart'));
            self::assertNull($compare->result, 'A legacy key needs a positive route');
            $network->within('recipient', static function () use ($recipient, $key): void {
                $delta = Hilos::$cluster->clientConnections()->diffLocal([$key]);
                $recipient->broadcastConnectionsDelta($delta['opened'], $delta['closed']);
            });
            $network->run();
            self::assertNull($compare->result, 'The cold RT copy cannot certify the live socket');
            $network->within('recipient', static function () use ($manager, $recipient): void {
                $manager->rtCopyConfirmation()->awaitPeers(false);
                $recipient->resumeConnectionsOrdersOnLocalFact(false);
            });
            $network->run();
            self::assertSame(ConnectionOrderResult::Empty, $compare->result);

            $join = $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 0, 'cart:a', ['unit' => 'kg'], 'cart'), 'recipient');
            self::assertSame(ConnectionOrderResult::Applied, $join->result);
            self::assertSame(ConnectionOrderResult::Applied,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 0, 'cartography:a', []))->result);
            self::assertSame(ConnectionOrderResult::Same,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 0, 'cart:a', family: 'cart'))->result);
            self::assertSame(ConnectionOrderResult::Different,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 0, family: 'cart'))->result);
            self::assertSame(ConnectionOrderResult::Applied,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 0, 'cart:b', ['unit' => 'lb'], 'cart'))->result);
            self::assertSame([], $registry->acceptKeysForGroup('cart:a'));
            self::assertSame([$key], $registry->acceptKeysForGroup('cart:b'));
            self::assertSame([$key], $registry->acceptKeysForGroup('cartography:a'));

            $prepare = static fn (): ?string => $network->within(
                'recipient', static fn () => $manager->prepareLocalGroupUpdate($target, 0, 'cart', 'cart:b'),
            );
            $revoked = $prepare();
            self::assertNotNull($revoked);
            $network->within('recipient', static fn () => $manager->revokeLocalGroupUpdate($target, $revoked));
            $rejectedUpdate = new ConnectionsGroupOperation(
                ConnectionsOrderKind::UpdateGroup, 0, 'cart:b', ['unit' => 'g'], groupOperationId: $revoked,
            );
            self::assertSame(ConnectionOrderResult::Stale, $submit($rejectedUpdate)->result);
            self::assertSame(['unit' => 'lb'], $registry->groupSubscriptionCandidates('cart:b')->current()?->params);

            $admitted = $prepare();
            $alsoAdmitted = $prepare();
            self::assertNotNull($admitted);
            self::assertNotNull($alsoAdmitted);
            self::assertNotSame($admitted, $alsoAdmitted);
            $update = new ConnectionsGroupOperation(ConnectionsOrderKind::UpdateGroup, 0, 'cart:b', ['unit' => 'kg'], groupOperationId: $admitted);
            $nextUpdate = new ConnectionsGroupOperation(
                ConnectionsOrderKind::UpdateGroup, 0, 'cart:b', ['count' => '2'], groupOperationId: $alsoAdmitted,
            );
            self::assertSame(ConnectionOrderResult::Applied, $submit($update)->result);
            self::assertSame(ConnectionOrderResult::Stale, $submit($update)->result);
            self::assertSame(['unit' => 'kg'], $registry->groupSubscriptionCandidates('cart:b')->current()?->params);
            self::assertSame(ConnectionOrderResult::Applied, $submit($nextUpdate)->result);
            self::assertSame(ConnectionOrderResult::Stale, $submit($nextUpdate)->result);
            self::assertSame(['unit' => 'kg', 'count' => '2'], $registry->groupSubscriptionCandidates('cart:b')->current()?->params);

            self::assertSame(ConnectionOrderResult::Applied,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::LeaveGroupFamily, 0, family: 'cart'))->result);
            self::assertSame(ConnectionOrderResult::Absent,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::LeaveGroupFamily, 0, family: 'cart'))->result);
            self::assertSame([$key], $registry->acceptKeysForGroup('cartography:a'));
            $next = $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 1, 'cart:c', [], 'cart'));
            self::assertNull($next->result, 'The topic can reach the socket before its next RT generation');
            $network->within('recipient', static function () use ($rt, $owner, $key, $recipient): void {
                ExecutionContext::setCurrentAgentId($owner);
                try {
                    $rt->connectionsRegistry()[$key]->actions->bindUser(null, resetMemberships: true);
                } finally {
                    ExecutionContext::setCurrentAgentId(null);
                }
                $recipient->resumeConnectionsOrdersOnLocalFact(false);
            });
            $network->run();
            self::assertSame(ConnectionOrderResult::Applied, $next->result);
            self::assertSame([], $registry->acceptKeysForGroup('cartography:a'));
            self::assertSame(ConnectionOrderResult::Stale,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::JoinGroup, 0, 'cart:b', [], 'cart'))->result);
            self::assertSame([$key], $registry->acceptKeysForGroup('cart:c'));
            $network->within('recipient', static fn () => $server->dropClient($client));
            self::assertSame(ConnectionOrderResult::Absent,
                $submit(new ConnectionsGroupOperation(ConnectionsOrderKind::CompareGroupFamily, 1, family: 'cart'))->result);
            self::assertSame([], $registry->getSubscribedAcceptKeys());
        } finally {
            if ($browserReader instanceof Socket) {
                socket_close($browserReader);
            }
            RtTruthSourceRegistry::unregisterAgent($owner);
            $network->close();
        }
    }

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
                    'reason' => 'This action is not available right now; try again later',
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
                self::callback(static function (SignalDTO $signal) use ($request, $inboundSession): bool {
                    $opening = $signal->signalSource;
                    return $signal->toArray() === $request->toArray() && $opening instanceof PeerPageOpening
                        && $opening->originNode === 'a' && $opening->originStart === $inboundSession->remoteStart
                        && $opening->agentId === 'products_agent' && $opening->acceptKey === 'viewer'
                        && $opening->page === 'products' && $opening->deliveryId === 'request-1' && $opening->relay === null;
                }),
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

    public function testParkedPostsCrossTheNumberedPeerSessionAndReturnToTheirOwnSockets(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a', router: new SignalRouter());
            $network->addNode('b');
            $pipe = $network->link('a', 'b');
            $network->run();

            $agentType = 'report_agent';
            $path = '/_test/report';
            $body = str_repeat("\xff", 1_048_576);
            $shortBody = "report\x00summary";
            $http = new HttpServer('127.0.0.1', 0);
            $router = new HttpRouter();
            $router->addAgentRoute(HttpConstants::METHOD_POST, $path, $agentType, ['0', 'X-Label']);
            $master = $network->within('a', static fn () => new DeliveryTestManager());
            $network->within('a', static fn () => Hilos::$cluster->registerClientSignalSink($master));

            $received = [];
            $sink = $this->createMock(AgentSignalSink::class);
            $sink->expects(self::exactly(2))->method('deliverSignalToAgent')->with($agentType, null)
                ->willReturnCallback(static function (string $type, ?string $index, SignalDTO $signal) use (&$received): void {
                    self::assertSame(SignalTypeConstants::HTTP_REQUEST, $signal->signalType->getType());
                    self::assertInstanceOf(HttpRequestDTO::class, $signal->data);
                    $received[] = $signal->data;
                });
            $network->within('b', static fn () => Hilos::$cluster->registerAgentSignalSink($sink));

            // Read the same byte stream that the peer parser sees, including its LF delimiters.
            $stream = '';
            $pipe->acceptorEnd()->onReadBatch = static function (string $bytes) use (&$stream): void {
                $stream .= $bytes;
            };
            $requests = $network->within('a', function () use ($http, $router, $path, $body, $shortBody): array {
                return [
                    $this->parkPeerPost($http, $router, $path, $body, "0: First report\r\n"),
                    $this->parkPeerPost($http, $router, $path, $shortBody, "0: Second report\r\nX-Label: Summary\r\n"),
                ];
            });
            $firstId = $requests[0][2]->data->correlationId;
            $secondId = $requests[1][2]->data->correlationId;
            self::assertNotSame($firstId, $secondId);
            $network->within('a', static function () use ($network, $requests, $agentType): void {
                foreach ($requests as [, , $signal]) {
                    self::assertTrue($network->server('a')->sendSignalToNode('b', $agentType, null, $signal));
                }
            });
            $network->run();
            self::assertSame([$firstId, $secondId], array_column($received, 'correlationId'));
            self::assertSame([$body, $shortBody], array_column($received, 'body'));
            self::assertSame([[0 => 'First report'], [0 => 'Second report', 'x-label' => 'Summary']], array_column($received, 'headers'));
            self::assertSame(['a', 'a'], array_column($received, 'originNodeId'));

            $requestLines = $this->peerLinesOfType(preg_split('/(?<=\n)/', $stream, -1, PREG_SPLIT_NO_EMPTY), PeerSignalDTO::MESSAGE_TYPE);
            self::assertCount(2, $requestLines);
            foreach ($requestLines as $line) {
                $wire = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('a', $wire[PeerSignalDTO::FIELD_ORIGIN_NODE_ID]);
                self::assertSame('b', $wire[PeerSignalDTO::FIELD_TARGET_NODE_ID]);
                self::assertIsInt($wire[PeerSessionWire::FIELD_SEQUENCE]);
                self::assertIsInt($wire[PeerSessionWire::FIELD_ACKNOWLEDGED]);
                self::assertSame(0, $wire[PeerSessionWire::FIELD_AFTER]);
                self::assertArrayNotHasKey(PeerRequestWire::FIELD_REQUEST_ID, $wire);
            }
            self::assertStringEndsWith("\n", $requestLines[0]);
            self::assertStringContainsString(str_repeat('\\/', 8), $requestLines[0]);
            // NodeMemoryCeilingsStartupGuard uses this value as the minimum JSON frame ceiling.
            self::assertLessThan(SocketConstants::MAX_AGENT_SIGNAL_BYTES, strlen($requestLines[0]));

            $firstHold = $http->heldRequestSource($firstId);
            self::assertNotNull($firstHold);
            $responses = [
                1 => [HttpConstants::HTTP_OK, 'second receipt',
                    "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nConnection: keep-alive\r\nContent-Length: 14\r\n\r\nsecond receipt"],
                0 => [HttpConstants::HTTP_NOT_FOUND, 'first report missing',
                    "HTTP/1.1 404 Not Found\r\nContent-Type: text/plain\r\nConnection: keep-alive\r\nContent-Length: 20\r\n\r\nfirst report missing"],
            ];
            foreach ($responses as $index => [$status, $receipt, $expected]) {
                $request = $received[$index];
                $reply = new SignalDTO(
                    new SignalSource(SignalSource::AGENT),
                    new SignalType(SignalTypeConstants::HTTP_REPLY),
                    new SignalName($request->correlationId),
                    HttpReplyDTO::response($request, $status, [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_TEXT], $receipt),
                );
                $network->within('b', static function () use ($network, $request, $reply): void {
                    self::assertTrue($network->server('b')->sendHttpReplyToNode($request->originNodeId, $reply));
                });
                $network->run();

                [$client, $reader] = $requests[$index];
                $client->write();
                $transport = new PlainSocketTransport($reader);
                self::assertSame($expected, $transport->read(4096));
                self::assertSame('', $transport->read(4096));
                [$other, $otherReader] = $requests[1 - $index];
                $other->write();
                self::assertSame('', new PlainSocketTransport($otherReader)->read(4096));
                self::assertNull($http->heldRequestSource($request->correlationId));
                if ($index === 1) {
                    self::assertSame($firstHold, $http->heldRequestSource($firstId));
                }
            }

            $replyLines = $this->peerLinesOfType($pipe->deliveredFrames('b'), PeerHttpReplyDTO::MESSAGE_TYPE);
            self::assertCount(2, $replyLines);
            foreach ([$secondId, $firstId] as $index => $id) {
                $wire = json_decode($replyLines[$index], true, flags: JSON_THROW_ON_ERROR);
                self::assertIsInt($wire[PeerSessionWire::FIELD_SEQUENCE]);
                self::assertIsInt($wire[PeerSessionWire::FIELD_ACKNOWLEDGED]);
                self::assertArrayNotHasKey(PeerSessionWire::FIELD_AFTER, $wire);
                $frame = PeerDTO::fromWire($replyLines[$index]);
                self::assertInstanceOf(PeerHttpReplyDTO::class, $frame);
                self::assertSame('b', $frame->originNodeId);
                self::assertSame('a', $frame->targetNodeId);
                self::assertInstanceOf(HttpReplyDTO::class, $frame->signal->data);
                self::assertSame($id, $frame->signal->data->correlationId);
                self::assertSame('a', $frame->signal->data->originNodeId);
            }
        } finally {
            $network->close();
        }
    }

    /**
     * @param list<string> $lines Read lines, with the delimiter when captured from the raw stream
     * @param string $type Peer frame type to keep
     * @return list<string> Lines of that type, in delivery order
     */
    private function peerLinesOfType(array $lines, string $type): array
    {
        return array_values(array_filter($lines, static fn (string $line): bool => ScriptedPeerTransport::frameType($line) === $type));
    }

    /**
     * @param HttpServer $server Origin node's HTTP server
     * @param HttpRouter $router Router mounted on the originating client
     * @param string $path Declared fixture path
     * @param string $body Request bytes
     * @param string $headers Raw selected header lines with CRLF
     * @return array{HttpClient, Socket, SignalDTO} Parked client, its reader, and the request queued by the client
     */
    private function parkPeerPost(HttpServer $server, HttpRouter $router, string $path, string $body, string $headers): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        array_push($this->sockets, ...$pair);
        self::assertTrue(socket_set_nonblock($pair[0]));
        self::assertTrue(socket_set_nonblock($pair[1]));
        $client = new HttpClient($pair[0], server: $server);
        $client->setRouter($router);
        $bytes = strlen($body);
        $request = "POST {$path} HTTP/1.1\r\nHost: daemon\r\nContent-Length: {$bytes}\r\n{$headers}\r\n{$body}";
        foreach (str_split($request, 8192) as $portion) {
            self::assertSame(strlen($portion), socket_write($pair[1], $portion));
            $client->read();
        }

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(SignalDTO::class, $signal);
        self::assertInstanceOf(HttpRequestDTO::class, $signal->data);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $signal->data->correlationId);
        self::assertNotNull($server->heldRequestSource($signal->data->correlationId));
        return [$client, $pair[1], $signal];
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
                ConnectionsOrderKind::Close => ['ak-1', 'ak-2'],
                ConnectionsOrderKind::LeaveGroups => [
                    ClusterAcceptKey::compose('recipient', str_repeat('a', ClusterAcceptKey::RANDOM_LENGTH)),
                    ClusterAcceptKey::compose('recipient', str_repeat('b', ClusterAcceptKey::RANDOM_LENGTH)),
                ],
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
            $network->within('issuer', static function () use ($issuer, $kind, $keys): void {
                if ($kind === ConnectionsOrderKind::LeaveGroups) {
                    foreach ($keys as $key) {
                        $issuer->requestSocketGroupOrder(new ConnectionsGroupRequest($key, throughMembershipGeneration: 3));
                    }
                    return;
                }

                match ($kind) {
                    ConnectionsOrderKind::Close => $issuer->broadcastConnectionDrop($keys),
                    ConnectionsOrderKind::ReassessConnection => $issuer->broadcastPageAccessReassess(new SignalDTO(
                        new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_CONNECTIONS),
                        new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_CONNECTIONS), new PageAccessReassessConnectionsSignalData($keys),
                    )),
                    ConnectionsOrderKind::ReassessUser => $issuer->broadcastPageAccessReassess(new SignalDTO(
                        new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::PAGE_ACCESS_REASSESS_USER),
                        new SignalName(SignalConstants::PAGE_ACCESS_REASSESS_USER), new PageAccessReassessUserSignalData(41),
                    )),
                };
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
             * @param string $acceptKey Connection named by a socket-order route
             * @return bool Whether this fake owns the physical address
             */
            public function hasLocalConnection(string $acceptKey): bool
            {
                return false;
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
            public function retirePeerGroupConnections(string $nodeId, array $closed): void
            {
            }

            public function retirePeerGroupJoin(ConnectionsOrder $order): void
            {
            }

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
            ...PeerTestVoting::startupFor('node-a'),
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
            PeerProtocol::VERSION, 'node-b', 'Node node-b', NodeRole::Master, [], PeerTestMarkers::onWire(), $start, PeerTestLimits::onWire(),
            PeerTestVoting::forRole('node-b'), null,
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
