<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Cluster\BrowserEntranceState;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Consensus\ClusterConsensusConfig;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\ConsensusMesh;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\LocalNodeAnnouncer;
use Hilos\Cluster\NullLeadershipObserver;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHeartbeatDTO;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonDeparture;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\ProtectedModeWatchdog;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\SocketException;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Tests\Fixtures\TimerRegistrationFixture;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestVoting;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;

require_once __DIR__ . '/Socket/WebSocket/WebSocketClientDeliveryTest.php';

/** A drain closes the master's browser entrance, moves its browsers away and gives the entrance back (HIL-2781). */
final class DaemonManagerBrowserEntranceTest extends TestCase
{
    private ?EnvAccessor $previousEnv = null;

    private ?ClusterContext $previousCluster = null;

    private ?SignalRouter $previousRouter = null;

    private string $logFile = '';

    /** @var list<array{BrowserEntranceTestManager, EventLoop}> Native bindings released after each case */
    private array $bindings = [];

    /** @var list<array{DeliveryTestClient, Socket}> Real browser connections and their far ends */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        $this->previousCluster = Hilos::$cluster;
        $this->previousRouter = Hilos::$sr;
        Hilos::$env = new EnvAccessor();
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-browser-entrance');
        Logger::setLogFile($this->logFile);
    }

    protected function tearDown(): void
    {
        foreach ($this->bindings as [$manager, $loop]) {
            new ReflectionMethod(DaemonManager::class, 'detachReadinessEventLoop')->invoke($manager);
            new ReflectionMethod(DaemonManager::class, 'detachBrowserEntranceEventLoop')->invoke($manager);
            $loop->close();
        }
        foreach ($this->connections as [$client, $peer]) {
            $client->close();
            socket_close($peer);
        }
        Logger::resetLogFile();
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$cluster = $this->previousCluster;
        Hilos::$sr = $this->previousRouter;
        foreach (['CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE'] as $key) {
            putenv($key);
        }

        parent::tearDown();
    }

    public function testOnlyAMasterOfAClusterNamesItsEntranceAndSaysOpenOnceThePortListens(): void
    {
        $coordinator = $this->cluster('master');
        [$manager, $server] = $this->readyManager();
        $this->assertSame($manager, Hilos::$cluster->browserEntrance());
        $this->assertSame(BrowserEntranceState::Starting, Hilos::$cluster->localBrowserEntrance());

        $server->refusals = [BrowserEntranceTestServer::REFUSES];
        $this->passReadiness($coordinator, $manager);
        $this->assertSame(1, $server->startCount);
        $this->assertSame(
            BrowserEntranceState::Starting,
            Hilos::$cluster->localBrowserEntrance(),
            'a port that did not come up at the ordinary start is not named open',
        );

        $coordinator = $this->cluster('master');
        [$manager, $server] = $this->readyManager();
        $this->passReadiness($coordinator, $manager);
        $this->assertTrue($server->isRunning());
        $this->assertSame(BrowserEntranceState::Open, Hilos::$cluster->localBrowserEntrance());

        $this->cluster('slave');
        $this->readyManager();
        $this->assertNull(Hilos::$cluster->browserEntrance(), 'a worker node hands the cluster no port');
        $this->assertNull(Hilos::$cluster->localBrowserEntrance(), 'and names no state, not even starting');

        foreach (['CLUSTER_ENABLED', 'CLUSTER_NODE_ROLE'] as $key) {
            putenv($key);
        }
        Hilos::$cluster = new ClusterContext();
        [$manager, $server] = $this->readyManager();
        $this->tick($manager);
        $this->assertTrue($server->isRunning(), 'off-cluster the port opens as before');
        $this->assertNull(Hilos::$cluster->browserEntrance());
        $this->assertNull(Hilos::$cluster->localBrowserEntrance());
    }

    public function testWithdrawalClosesThePortKeepsTheSocketsAndAsksEachBrowserOnce(): void
    {
        [$manager, $server] = $this->openMaster();
        $this->bind($manager);
        $first = $this->connect($server);
        $second = $this->connect($server);
        $handshaking = $this->connect($server);
        $handshaking->acceptKey = '';

        Hilos::$cluster->browserEntrance()->withdraw();

        $this->assertFalse($server->isRunning());
        $this->assertSame(1, $server->stopCount);
        $this->assertCount(3, $server->getClients());
        $this->assertSame(BrowserEntranceState::Leaving, Hilos::$cluster->localBrowserEntrance());
        $this->dispatchSignals($manager);
        foreach ([$first, $second] as $browser) {
            $this->assertCount(1, $browser->prepared);
            $this->assertSame('{"type":"connection_move","data":{"waitMs":10000}}', $browser->prepared[0]->json);
            $this->assertFalse($browser->shouldClose());
        }
        $this->assertSame([], $handshaking->prepared, 'an unfinished handshake is not asked: the deadline closes it');
        $this->assertFalse($handshaking->shouldClose());

        Hilos::$cluster->browserEntrance()->withdraw();
        $this->dispatchSignals($manager);
        $this->assertCount(1, $first->prepared, 'a repeated withdrawal asks nobody again');
        $this->assertSame(1, $server->stopCount);
    }

    public function testDeadlineClosesWhoeverStayedInPortionsAndTheEntranceIsClosedAfterItsLastSocket(): void
    {
        [$manager, $server] = $this->openMaster();
        $loop = $this->bind($manager);
        $browsers = [];
        for ($index = 0; $index < 65; $index++) {
            $browsers[] = $this->connect($server);
        }
        $handshaking = $this->connect($server);
        $handshaking->acceptKey = '';
        $handshaking->sendFrame('{"type":"unfinished"}');
        $owed = $browsers[0];
        $owed->sendFrame('{"type":"owed"}');
        $before = hrtime(true) / 1e9;

        $manager->withdraw();

        $timer = $this->leaveTimer($manager);
        $this->assertEqualsWithDelta(15.0, $timer->getDeadline() - $before, 1.0);
        $this->pump($loop);
        $this->assertSame(0, $this->closing($server), 'nobody is closed before the deadline');

        $timer->armAt(hrtime(true) / 1e9 - 1.0);
        $loop->tick();
        $this->assertSame(63, $this->closing($server), 'one portion: 64 sockets visited, the one owed a frame still writing');
        $this->assertTrue($loop->hasReadyWork(), 'the remainder cues its own next portion');
        $this->pump($loop);
        $this->assertSame(65, $this->closing($server));
        $this->assertTrue($handshaking->shouldClose(), 'an unfinished handshake is closed at once, whatever it was still owed');
        $this->assertFalse($loop->hasReadyWork());
        $this->assertNull($this->leaveTimer($manager), 'a finished closing holds no handle');

        $this->assertFalse($owed->shouldClose(), 'a browser still owed a frame is not cut off');
        $pending = $owed->transportBytes();
        $owed->feed("\x89\x80\x00\x00\x00\x00");
        $this->assertSame($pending, $owed->transportBytes(), 'and is no longer read: its ping gets no pong');
        $owed->write();
        $this->assertTrue($owed->shouldClose());
        $this->assertStringContainsString('{"type":"owed"}', (string)new PlainSocketTransport($this->peerOf($owed))->read(4096));

        $this->assertSame(BrowserEntranceState::Leaving, Hilos::$cluster->localBrowserEntrance());
        foreach ($browsers as $browser) {
            $server->removeClient($browser);
        }
        $this->dispatchSignals($manager);
        $this->nameEmptied($manager);
        $this->assertSame(
            BrowserEntranceState::Leaving,
            Hilos::$cluster->localBrowserEntrance(),
            'a handshake that never finished still holds the entrance',
        );
        $runnable = new ReflectionMethod(DaemonManager::class, 'hasRunnableMasterWork');
        // The fixture never runs the watchdog's own phase; its initial fact would answer for every pass.
        new ReflectionProperty(ProtectedModeWatchdog::class, 'checkReady')->setValue(
            new ReflectionProperty(DaemonManager::class, 'protectedModeWatchdog')->getValue($manager),
            false,
        );
        $this->assertFalse($runnable->invoke($manager));
        $server->removeClient($handshaking);
        $this->assertTrue($runnable->invoke($manager), 'the emptied entrance is work for the next pass, whatever removed the socket');
        $this->nameEmptied($manager);
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance());
        $this->assertFalse($runnable->invoke($manager));
    }

    public function testRestoreBeforeTheDeadlineCancelsTheClosingsLeftAndOpensThePort(): void
    {
        [$manager, $server] = $this->openMaster();
        $loop = $this->bind($manager);
        for ($index = 0; $index < 66; $index++) {
            $this->connect($server);
        }

        $manager->withdraw();
        $first = $this->leaveTimer($manager);
        $first->armAt(hrtime(true) / 1e9 - 1.0);
        $loop->tick();
        $this->assertSame(64, $this->closing($server));
        $this->assertTrue($loop->hasReadyWork());

        $manager->restore();

        $this->pump($loop);
        $this->assertSame(64, $this->closing($server), 'the closings still owed are dropped with the withdrawal');
        $this->assertNull($this->leaveTimer($manager));
        $this->assertTrue($server->isRunning());
        $this->assertSame(2, $server->startCount);
        $this->assertSame(BrowserEntranceState::Open, Hilos::$cluster->localBrowserEntrance());

        $manager->withdraw();
        $first = $this->leaveTimer($manager);
        $first->armAt(hrtime(true) / 1e9 - 1.0);
        $manager->restore();
        $before = hrtime(true) / 1e9;
        $manager->withdraw();
        $this->pump($loop);
        $this->assertSame(64, $this->closing($server), 'a deadline of the lifted withdrawal closes nobody of the new one');
        $this->assertNotSame($first, $this->leaveTimer($manager));
        $this->assertEqualsWithDelta(15.0, $this->leaveTimer($manager)->getDeadline() - $before, 1.0);
        $this->assertSame(BrowserEntranceState::Leaving, Hilos::$cluster->localBrowserEntrance());

        $this->leaveTimer($manager)->armAt(hrtime(true) / 1e9 - 1.0);
        $this->pump($loop);
        $this->assertSame(66, $this->closing($server), 'its own deadline passes over the sockets already closing and closes the rest');
    }

    public function testRefusedPortIsLoggedAndTriedAgainWithoutStoppingTheMaster(): void
    {
        [$manager, $server] = $this->openMaster();
        $loop = $this->bind($manager);
        $manager->withdraw();
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance(), 'no socket to wait for');
        $server->refusals = [BrowserEntranceTestServer::FAILS_HALF_OPEN, BrowserEntranceTestServer::REFUSES];
        $before = hrtime(true) / 1e9;

        $manager->restore();

        $this->assertFalse($manager->isLeaving());
        $this->assertFalse($server->isRunning(), 'a port that came up and then failed is closed again');
        $this->assertSame(2, $server->stopCount);
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance(), 'open is not said of a busy port');
        $this->assertStringContainsString('Opening the browser entrance failed', (string)file_get_contents($this->logFile));
        $this->assertStringContainsString('the start hook failed', (string)file_get_contents($this->logFile));
        $this->assertEqualsWithDelta(5.0, $this->retryTimer($manager)->getDeadline() - $before, 1.0);

        $this->retryTimer($manager)->armAt(hrtime(true) / 1e9 - 1.0);
        $before = hrtime(true) / 1e9;
        $this->pump($loop);
        $this->assertSame(3, $server->startCount, 'a start that reports failure without an exception is a refusal too');
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance());
        $this->assertEqualsWithDelta(5.0, $this->retryTimer($manager)->getDeadline() - $before, 1.0);

        $this->retryTimer($manager)->armAt(hrtime(true) / 1e9 - 1.0);
        $this->pump($loop);
        $this->assertSame(4, $server->startCount);
        $this->assertTrue($server->isRunning());
        $this->assertSame(BrowserEntranceState::Open, Hilos::$cluster->localBrowserEntrance());
        $this->assertNull($this->retryTimer($manager), 'an open port owes no further attempt');
        $this->assertFalse($manager->isLeaving());

        $manager->withdraw();
        $server->refusals = [BrowserEntranceTestServer::REFUSES];
        $manager->restore();
        $retry = $this->retryTimer($manager);
        $retry->armAt(hrtime(true) / 1e9 - 1.0);
        $manager->withdraw();
        $this->pump($loop);
        $this->assertNull($this->retryTimer($manager), 'a new withdrawal drops the attempt');
        $this->assertSame(5, $server->startCount);
        $this->assertFalse($server->isRunning());
    }

    public function testWithdrawalBeforeReadinessKeepsThePortClosedAndStillPassesTheGate(): void
    {
        $mesh = new BrowserEntranceTestMesh();
        $coordinator = $this->cluster('master', $mesh);
        [$manager, $server] = $this->readyManager();

        $manager->withdraw();
        $manager->restore();
        $this->assertSame(0, $server->startCount, 'lifting a withdrawal before the gate opens nothing');
        $this->assertSame(BrowserEntranceState::Starting, Hilos::$cluster->localBrowserEntrance());

        $manager->withdraw();
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance());
        $this->passReadiness($coordinator, $manager);
        $this->assertSame(0, $server->startCount, 'the gate does not open a withdrawn entrance');
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance());

        $coordinator->tick(0.0);
        $coordinator->tick(1.0);
        PeerTestVoting::elect($coordinator, 2, 'm1');
        $coordinator->tick(1.1);
        $this->assertTrue($mesh->lastHeartbeat?->webSocketOpen, 'the withdrawn leader still tells its followers to open');

        $manager->restore();
        $this->assertSame(1, $server->startCount);
        $this->assertTrue($server->isRunning());
        $this->assertSame(BrowserEntranceState::Open, Hilos::$cluster->localBrowserEntrance());
    }

    public function testShutdownDropsTheDeadlineAndThePortRetry(): void
    {
        [$manager, $server] = $this->openMaster();
        $loop = $this->bind($manager);
        $browser = $this->connect($server);
        $manager->withdraw();
        $deadline = $this->leaveTimer($manager);
        $deadline->armAt(hrtime(true) / 1e9 - 1.0);

        $this->beginShutdown($manager);

        $this->pump($loop);
        $this->assertNull($this->leaveTimer($manager));
        $this->assertFalse($browser->shouldClose(), 'the goodbye is the shutdown\'s own, after the workers');
        $this->assertSame(1, $server->stopCount, 'a port already closed is left alone');

        [$manager, $server] = $this->openMaster();
        $loop = $this->bind($manager);
        $manager->withdraw();
        $server->refusals = [BrowserEntranceTestServer::REFUSES];
        $manager->restore();
        $this->retryTimer($manager)->armAt(hrtime(true) / 1e9 - 1.0);

        $this->beginShutdown($manager);

        $this->pump($loop);
        $this->assertNull($this->retryTimer($manager));
        $this->assertSame(2, $server->startCount, 'a node on its way out does not take the port back');

        [$manager, $server] = $this->openMaster();
        $this->bind($manager);
        $browser = $this->connect($server);
        $manager->handleShutdown();
        $manager->withdraw();
        $this->assertNull($this->leaveTimer($manager), 'a node already leaving arms no deadline of its own');
        $this->dispatchSignals($manager);
        $this->assertSame([], $browser->prepared);
        $this->assertSame(BrowserEntranceState::Leaving, Hilos::$cluster->localBrowserEntrance());
        $manager->restore();
        $this->assertFalse($server->isRunning());
        $this->assertNull($this->retryTimer($manager));
    }

    public function testThePortThrowsNothingAndAnEntropyRefusalStopsTheNode(): void
    {
        [$manager, $server] = $this->openMaster();
        $this->bind($manager);
        $this->connect($server);
        $server->stopFailure = new RuntimeException('the listener did not close');

        $manager->withdraw();

        $this->assertStringContainsString('Browser entrance: closing the port failed', (string)file_get_contents($this->logFile));
        $this->assertNotNull($this->leaveTimer($manager), 'the steps behind the failed one still run');
        $this->assertSame(BrowserEntranceState::Leaving, Hilos::$cluster->localBrowserEntrance());
        $this->assertFalse($manager->isLeaving(), 'an ordinary failure is only logged');

        [$manager, $server] = $this->openMaster();
        $this->bind($manager, $this->loopWithoutTimers());
        $this->connect($server);

        $manager->withdraw();

        $this->assertStringContainsString(
            'Browser entrance: arming the leave deadline refused by the event loop; stopping this node',
            (string)file_get_contents($this->logFile),
        );
        $this->assertTrue($manager->isLeaving(), 'nothing else would close the browsers that stay');
        $this->assertSame(DaemonDeparture::Failed, $manager->departure());
        $this->assertFalse($server->isRunning());
        $this->assertSame(BrowserEntranceState::Leaving, Hilos::$cluster->localBrowserEntrance(), 'the state is still named');

        [$manager, $server] = $this->openMaster();
        $this->bind($manager, $this->loopWithoutTimers());
        $manager->withdraw();
        $this->assertFalse($manager->isLeaving(), 'without a browser to wait for no deadline is armed');
        $server->refusals = [BrowserEntranceTestServer::REFUSES];

        $manager->restore();

        $this->assertStringContainsString(
            'Browser entrance: opening the port refused by the event loop; stopping this node',
            (string)file_get_contents($this->logFile),
        );
        $this->assertTrue($manager->isLeaving(), 'nothing else would try the busy port again');
        $this->assertSame(DaemonDeparture::Failed, $manager->departure());
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance());

        [$manager] = $this->openMaster();
        Hilos::$cluster->registerLocalAnnouncer(new BrowserEntranceTestAnnouncer());

        $manager->withdraw();

        $this->assertTrue($manager->isLeaving());
        $this->assertSame(DaemonDeparture::Failed, $manager->departure());
        $this->assertSame(BrowserEntranceState::Closed, Hilos::$cluster->localBrowserEntrance());
    }

    /**
     * @param string $role Local cluster role
     * @param ?BrowserEntranceTestMesh $mesh Mesh to observe, or a fresh one
     * @return ClusterCoordinator Installed local coordinator of a fresh cluster context
     */
    private function cluster(string $role, ?BrowserEntranceTestMesh $mesh = null): ClusterCoordinator
    {
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=m2');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=' . $role);
        $coordinator = PeerTestVoting::coordinator(
            new ClusterConsensusConfig('m2', ['m1', 'm2', 'm3'], 2, 1000, 1000, 100),
            $mesh ?? new BrowserEntranceTestMesh(),
            new NullLeadershipObserver(),
        );
        $context = new ClusterContext();
        $context->registerLeadership($coordinator);
        Hilos::$cluster = $context;

        return $coordinator;
    }

    /** @return array{BrowserEntranceTestManager, BrowserEntranceTestServer} Daemon with ready workers and its browser server */
    private function readyManager(): array
    {
        $manager = new BrowserEntranceTestManager();
        $server = new BrowserEntranceTestServer();
        $manager->registerServer($server);
        $manager->registerServer(new BrowserEntranceTestWorkerServer());
        new ReflectionProperty(DaemonManager::class, 'workersReady')->setValue($manager, true);

        return [$manager, $server];
    }

    /** @return array{BrowserEntranceTestManager, BrowserEntranceTestServer} Master of a cluster past its readiness, port open */
    private function openMaster(): array
    {
        $coordinator = $this->cluster('master');
        [$manager, $server] = $this->readyManager();
        $this->passReadiness($coordinator, $manager);

        return [$manager, $server];
    }

    /**
     * @param ClusterCoordinator $coordinator Follower's coordinator, told that the leader's port is open
     * @param BrowserEntranceTestManager $manager Daemon whose readiness gate is passed
     */
    private function passReadiness(ClusterCoordinator $coordinator, BrowserEntranceTestManager $manager): void
    {
        $coordinator->onHeartbeat(new PeerHeartbeatDTO(1, 'm1', true));
        $this->tick($manager);
    }

    /** @param BrowserEntranceTestManager $manager Daemon whose readiness gate is evaluated once */
    private function tick(BrowserEntranceTestManager $manager): void
    {
        new ReflectionMethod(DaemonManager::class, 'tickReadiness')->invoke($manager);
    }

    /**
     * @param BrowserEntranceTestManager $manager Master to bind to a real native loop
     * @param ?EventLoop $loop Loop to bind to, or a fresh one
     * @return EventLoop Loop the master's timers are armed on
     */
    private function bind(BrowserEntranceTestManager $manager, ?EventLoop $loop = null): EventLoop
    {
        $loop ??= new EventLoop();
        $manager->useLoop($loop);
        $this->bindings[] = [$manager, $loop];

        return $loop;
    }

    /** @return EventLoop Loop whose native base refuses every timer */
    private function loopWithoutTimers(): EventLoop
    {
        return TimerRegistrationFixture::loop(static function (): never {
            throw new RuntimeException('no native timer');
        });
    }

    /** @param EventLoop $loop Native loop whose bounded portions are drained without waiting */
    private function pump(EventLoop $loop): void
    {
        for ($portion = 0; $portion < 8; ++$portion) {
            $loop->tick();
        }
    }

    /**
     * @param BrowserEntranceTestServer $server Browser server that takes the connection
     * @return DeliveryTestClient Browser past its handshake, on a real socket pair
     */
    private function connect(BrowserEntranceTestServer $server): DeliveryTestClient
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $client = new DeliveryTestClient($pair[0]);
        $this->connections[] = [$client, $pair[1]];
        $server->attach($client);

        return $client;
    }

    /**
     * @param DeliveryTestClient $client Browser of this case
     * @return Socket Far end of its socket pair
     */
    private function peerOf(DeliveryTestClient $client): Socket
    {
        foreach ($this->connections as [$candidate, $peer]) {
            if ($candidate === $client) {
                return $peer;
            }
        }
        self::fail('the browser was not connected by this case');
    }

    /**
     * @param BrowserEntranceTestServer $server Browser server of the case
     * @return int Connected sockets already marked to close
     */
    private function closing(BrowserEntranceTestServer $server): int
    {
        return count(array_filter($server->getClients(), static fn (WebSocketClientInterface $client): bool => $client->shouldClose()));
    }

    /** @param BrowserEntranceTestManager $manager Master whose queued signals are delivered */
    private function dispatchSignals(BrowserEntranceTestManager $manager): void
    {
        new ReflectionMethod(DaemonManager::class, 'dispatchSignals')->invoke($manager);
    }

    /** @param BrowserEntranceTestManager $manager Master whose loop pass reaches the emptied-entrance phase */
    private function nameEmptied(BrowserEntranceTestManager $manager): void
    {
        new ReflectionMethod(DaemonManager::class, 'nameEmptiedBrowserEntrance')->invoke($manager);
    }

    /** @param BrowserEntranceTestManager $manager Master whose shutdown entry step runs */
    private function beginShutdown(BrowserEntranceTestManager $manager): void
    {
        $manager->handleShutdown();
        new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($manager, microtime(true));
        new ReflectionMethod(DaemonManager::class, 'initiateShutdown')->invoke($manager);
    }

    /**
     * @param BrowserEntranceTestManager $manager Owner of the leave deadline
     * @return ?EventLoopTimer Armed deadline, null when no withdrawal waits for its browsers
     */
    private function leaveTimer(BrowserEntranceTestManager $manager): ?EventLoopTimer
    {
        return new ReflectionProperty(DaemonManager::class, 'browserLeaveTimer')->getValue($manager);
    }

    /**
     * @param BrowserEntranceTestManager $manager Owner of the port retry
     * @return ?EventLoopTimer Next attempt to take the port, null when none is owed
     */
    private function retryTimer(BrowserEntranceTestManager $manager): ?EventLoopTimer
    {
        return new ReflectionProperty(DaemonManager::class, 'browserEntranceRetryTimer')->getValue($manager);
    }
}

/** Daemon whose loop, exit flag and departure the test reads directly. */
final class BrowserEntranceTestManager extends DaemonManager
{
    /** @param EventLoop $loop Native loop the master's timers are armed on */
    public function useLoop(EventLoop $loop): void
    {
        $this->eventLoop = $loop;
    }

    /** @return bool Whether the node was asked to stop */
    public function isLeaving(): bool
    {
        return $this->shouldExit;
    }

    /** @return DaemonDeparture Why the node leaves */
    public function departure(): DaemonDeparture
    {
        return $this->departure;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new BrowserEntranceTestAgentManager();
    }
}

/** Agent manager whose factory is never called. */
final class BrowserEntranceTestAgentManager extends AgentManagerDaemon
{
    /**
     * @param string $agentType Unused type
     * @param ?string $agentIndex Unused index
     * @return AgentDaemonInterface Never returned
     * @throws AgentDaemonCreationFailedException Always; this test starts no agents
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('the browser entrance test starts no agent');
    }
}

/** Browser server whose port opens, refuses or fails after coming up, without binding a socket. */
final class BrowserEntranceTestServer extends WebSocketServer
{
    public const string REFUSES = 'refuses';

    public const string FAILS_HALF_OPEN = 'fails half open';

    public int $startCount = 0;

    public int $stopCount = 0;

    /** @var list<string> Outcomes of the next starts, in order; an empty list opens the port */
    public array $refusals = [];

    /** @var ?RuntimeException Failure of every stop, after the listener is down */
    public ?RuntimeException $stopFailure = null;

    public function __construct()
    {
        parent::__construct('127.0.0.1', 0);
    }

    /**
     * @return bool Whether the fake listener is open
     * @throws SocketException When the next outcome is a start hook failing after the listener came up
     */
    public function start(): bool
    {
        $this->startCount++;
        $outcome = array_shift($this->refusals);
        if ($outcome === self::REFUSES) {
            return false;
        }
        $this->isRunning = true;
        if ($outcome === self::FAILS_HALF_OPEN) {
            throw new SocketException('the start hook failed');
        }

        return true;
    }

    public function stop(): void
    {
        $this->stopCount++;
        $this->isRunning = false;
        if ($this->stopFailure !== null) {
            throw $this->stopFailure;
        }
    }

    /** @param WebSocketClient $client Browser connection joining the roster */
    public function attach(WebSocketClient $client): void
    {
        $this->addClient($client);
    }

    protected function onStart(): void
    {
    }

    /**
     * @param resource $socket Unused accepted socket
     * @return WebSocketClientInterface Never returned
     * @throws SocketException Always; browsers of this test are attached directly
     */
    protected function onCreateClient($socket): WebSocketClientInterface
    {
        throw new SocketException('the browser entrance test accepts no browsers');
    }
}

/** An empty worker transport lets the real signal dispatcher deliver to the browsers. */
final class BrowserEntranceTestWorkerServer extends WorkerServer
{
    public function __construct()
    {
    }

    protected function onStart(): void
    {
    }
}

/** Mesh with all three masters online and the last heartbeat observable. */
final class BrowserEntranceTestMesh implements ConsensusMesh
{
    public ?PeerHeartbeatDTO $lastHeartbeat = null;

    /** @return ?string File ID of the live master */
    public function liveMasterFileId(string $nodeId): ?string
    {
        return in_array($nodeId, ['m1', 'm2', 'm3'], true) ? PeerTestVoting::fileId($nodeId) : null;
    }

    public function publishLocalVoting(): void
    {
    }

    /**
     * @param int $term Local term ignored by this fixture
     * @param bool $leads Local claim ignored by this fixture
     */
    public function publishLeadership(int $term, bool $leads): void
    {
    }

    /** @param PeerDTO $frame Frame to record when it is a heartbeat */
    public function broadcastToMasters(PeerDTO $frame): void
    {
        if ($frame instanceof PeerHeartbeatDTO) {
            $this->lastHeartbeat = $frame;
        }
    }

    /**
     * @param string $nodeId Unused target
     * @param PeerDTO $frame Unused frame
     */
    public function sendToMaster(string $nodeId, PeerDTO $frame): void
    {
    }

    /**
     * @param string $nodeId Fixture target
     * @param VoterSetRecord $record Record no master saves in this fixture
     * @param Closure $onOutcome Never told
     */
    public function sendVoterRecord(string $nodeId, VoterSetRecord $record, Closure $onOutcome): void
    {
    }
}

/** Peer announcer whose platform refuses entropy while the entrance is announced. */
final class BrowserEntranceTestAnnouncer implements LocalNodeAnnouncer
{
    public function announceLocalNode(): void
    {
    }

    /** @throws RandomException Always; the secure random source refuses */
    public function announceBrowserEntrance(): void
    {
        throw new RandomException('no entropy');
    }
}
