<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Cluster\ClientMesh;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Cluster\Peer\Topic\ConnectionsApplied;
use Hilos\Cluster\Peer\Topic\ConnectionsOrder;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\SocketException;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * A rotated session drops its local sockets and asks every other master for the rest.
 *
 * The local close path itself is covered by test:connection:drop; this seam pins which
 * keys are broadcast and that a failure on one key cannot strand the following keys.
 */
final class DaemonManagerSessionConnectionDropTest extends TestCase
{
    public function testLocalKeysAreClosedAndOnlyMissingKeysAreBroadcastOnce(): void
    {
        $daemon = new SessionConnectionDropTestManager(['ak-local-1', 'ak-local-2']);
        $daemon->mesh = new SessionConnectionDropTestMesh();

        $daemon->dropSessionConnections(['ak-local-1', 'ak-remote', 'ak-local-2']);

        $this->assertSame(['ak-local-1', 'ak-local-2'], $daemon->closed);
        $this->assertSame([['ak-remote']], $daemon->mesh->drops);
    }

    public function testAllLocalKeysNeedNoPeerFrame(): void
    {
        $daemon = new SessionConnectionDropTestManager(['ak-local']);
        $daemon->mesh = new SessionConnectionDropTestMesh();

        $daemon->dropSessionConnections(['ak-local']);

        $this->assertSame(['ak-local'], $daemon->closed);
        $this->assertSame([], $daemon->mesh->drops);
    }

    public function testWithoutAMeshTheLocalCloseStillHappens(): void
    {
        $daemon = new SessionConnectionDropTestManager(['ak-local']);

        $daemon->dropSessionConnections(['ak-local', 'ak-remote']);

        $this->assertSame(['ak-local'], $daemon->closed);
    }

    public function testReceivedCloseOrdersCloseOnlySocketsHeldHereWithoutForwarding(): void
    {
        $daemon = new SessionConnectionDropTestManager([]);
        $daemon->mesh = new SessionConnectionDropTestMesh();
        $server = new DropOrderTestWebSocketServer('127.0.0.1', 0);
        $daemon->holdBrowserServer($server);
        $client = DropOrderTestClient::createSocketless();
        $client->acceptKey = 'ak-local';
        $client->testSocket = new stdClass();
        $server->hold($client);

        $remote = new ConnectionsOrder(1, 'node-a', 'local-start', ConnectionsOrderKind::Close, acceptKey: 'ak-remote');
        $local = new ConnectionsOrder(2, 'node-a', 'local-start', ConnectionsOrderKind::Close, acceptKey: 'ak-local');
        $isCurrent = static fn (): bool => true;
        self::assertSame(ConnectionOrderResult::Absent, $this->outcome(
            $daemon->applyConnectionOrder($remote, new ConnectionsApplied('node-b', 'remote-start', $remote->id), $isCurrent),
        ));
        self::assertNotNull($client->getSocket());
        self::assertSame(ConnectionOrderResult::Closed, $this->outcome(
            $daemon->applyConnectionOrder($local, new ConnectionsApplied('node-b', 'remote-start', $local->id), $isCurrent),
        ));
        self::assertNull($client->getSocket());
        self::assertSame([], $daemon->mesh->drops);
    }

    public function testAnOrderRetriesTheExactSocketAfterItsSlotWasRemoved(): void
    {
        $daemon = new SessionConnectionDropTestManager([]);
        $server = new DropOrderTestWebSocketServer('127.0.0.1', 0);
        $daemon->holdBrowserServer($server);
        $client = DropOrderTestClient::createSocketless();
        $client->acceptKey = 'old-tab';
        $client->testSocket = new stdClass();
        $client->failures = 2;
        $server->hold($client);

        $order = new ConnectionsOrder(1, 'b', 'recipient', ConnectionsOrderKind::Close, 'old-tab');
        $identity = new ConnectionsApplied('a', 'publisher', $order->id);
        $attempt = static fn (): Generator => $daemon->applyConnectionOrder($order, $identity, static fn (): bool => true);
        self::assertSame(ConnectionOrderResult::Deferred, $this->outcome($attempt()));
        self::assertSame([], $server->getClients());
        self::assertSame(ConnectionOrderResult::Deferred, $this->outcome($attempt()));

        $new = DropOrderTestClient::createSocketless();
        $new->acceptKey = $client->acceptKey;
        $new->testSocket = new stdClass();
        $server->hold($new);
        self::assertSame(ConnectionOrderResult::Closed, $this->outcome($attempt()));
        self::assertNull($client->getSocket());
        self::assertNotNull($new->getSocket());
        self::assertSame([$new], array_values($server->getClients()));

        $absent = new ConnectionsOrder(2, 'b', 'recipient', ConnectionsOrderKind::Close, 'missing-tab');
        $absentIdentity = new ConnectionsApplied('a', 'publisher', $absent->id);
        self::assertSame(ConnectionOrderResult::Absent, $this->outcome(
            $daemon->applyConnectionOrder($absent, $absentIdentity, static fn (): bool => true),
        ));
    }

    private function outcome(Generator $attempt): ConnectionOrderResult
    {
        foreach ($attempt as $_) {
        }
        return $attempt->getReturn();
    }

    public function testOneFailedCloseDoesNotPreventTheNextOne(): void
    {
        $daemon = new SessionConnectionDropTestManager(['ak-fails', 'ak-next']);
        $daemon->failedKey = 'ak-fails';
        $daemon->mesh = new SessionConnectionDropTestMesh();

        $daemon->dropSessionConnections(['ak-fails', 'ak-next', 'ak-remote']);

        $this->assertSame(['ak-next'], $daemon->closed);
        $this->assertSame([['ak-remote']], $daemon->mesh->drops);
    }
}

/**
 * Records the daemon's socket-close and peer-send decisions without live sockets.
 */
final class SessionConnectionDropTestManager extends DaemonManager
{
    /** @var list<string> Keys this master holds */
    private array $localKeys;

    /** @var list<string> Keys closed here */
    public array $closed = [];

    /** @var ?string Key whose close fails */
    public ?string $failedKey = null;

    /** @var ?SessionConnectionDropTestMesh Peer mesh, absent off-cluster */
    public ?SessionConnectionDropTestMesh $mesh = null;

    /**
     * @param list<string> $localKeys Keys this master holds
     */
    public function __construct(array $localKeys)
    {
        parent::__construct();
        $this->localKeys = $localKeys;
    }

    /**
     * @param string $acceptKey Connection key to close
     * @return bool Whether this master held and closed the key
     * @throws SocketException When the nominated key's close fails
     */
    public function dropWebSocketConnection(string $acceptKey): bool
    {
        if ($acceptKey === $this->failedKey) {
            throw new SocketException('test close failure');
        }
        if (!in_array($acceptKey, $this->localKeys, true)) {
            return false;
        }

        $this->closed[] = $acceptKey;
        $this->localKeys = array_values(array_diff($this->localKeys, [$acceptKey]));

        return true;
    }

    /**
     * @param ?ClientMesh $mesh Peer server passed by the daemon
     * @param list<string> $acceptKeys Keys not held here
     */
    protected function dropConnectionsOnPeers(?ClientMesh $mesh, array $acceptKeys): void
    {
        parent::dropConnectionsOnPeers($this->mesh ?? $mesh, $acceptKeys);
    }

    public function holdBrowserServer(WebSocketServer $server): void
    {
        $this->servers[] = $server;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new SessionConnectionDropTestAgentManagerDaemon();
    }
}

final class DropOrderTestClient extends WebSocketClientTestProbe
{
    public ?stdClass $testSocket = null;
    public int $failures = 0;

    public function getSocket(): ?stdClass
    {
        return $this->testSocket;
    }

    public function detachEventLoop(): void
    {
    }

    public function close(): void
    {
        if ($this->failures > 0) {
            --$this->failures;
            throw new SocketException('physical close failed');
        }
        $this->testSocket = null;
    }
}

final class DropOrderTestWebSocketServer extends WebSocketServer
{
    public function hold(WebSocketClient $client): void
    {
        $this->addClient($client);
    }

    protected function onCreateClient($socket): WebSocketClient
    {
        throw new SocketException('The drop test creates its own clients');
    }

    protected function onStart(): void
    {
    }
}

/**
 * The drop tests never start an agent.
 */
final class SessionConnectionDropTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type to start
     * @param ?string $agentIndex Agent index to start
     * @return AgentDaemonInterface Never returned
     * @throws AgentDaemonCreationFailedException Always
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('the drop test starts no agent');
    }
}

/**
 * Records sibling-drop broadcasts while the daemon sees a peer mesh.
 */
final class SessionConnectionDropTestMesh implements ClientMesh
{
    /** @var list<list<string>> Broadcast connection-drop batches */
    public array $drops = [];

    /**
     * @param string $nodeId Target node
     * @param string $acceptKey Target connection
     * @param SignalDTO $signal Signal to send
     * @return bool Always true in this fake
     */
    public function sendSignalToClientNode(
        string $nodeId, string $acceptKey, SignalDTO $signal, ?string $pageRecoveryDeliveryId = null,
    ): bool
    {
        return true;
    }

    /**
     * @param SignalDTO $signal Signal to fan out
     */
    public function broadcastClientFanout(SignalDTO $signal): void
    {
    }

    /**
     * @param list<string> $acceptKeys Sibling keys to close
     */
    public function broadcastConnectionDrop(array $acceptKeys): void
    {
        $this->drops[] = $acceptKeys;
    }

    /**
     * @param SignalDTO $signal Page access re-decision announcement
     */
    public function broadcastPageAccessReassess(SignalDTO $signal): void
    {
    }

    /**
     * @param list<string> $acceptKeys Connections leaving every group
     */
    public function broadcastGroupLeaveAll(array $acceptKeys, int $throughMembershipGeneration): void
    {
    }

    /**
     * @param list<string> $opened Opened keys
     * @param list<string> $closed Closed keys
     */
    public function broadcastConnectionsDelta(array $opened, array $closed): void
    {
    }
}
