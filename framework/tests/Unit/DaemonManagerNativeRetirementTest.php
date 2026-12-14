<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Closure;
use Error;
use EventBufferEvent;
use Generator;
use Hilos\Cluster\NodeIdentity;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\DTO\PeerPingDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadAcceptedDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Files\Upload\UploadMemoryMaster;
use Hilos\Files\Upload\UploadMemoryPool;
use Hilos\Files\Upload\UploadMemoryPeer;
use Hilos\Files\Upload\DTO\UploadMemoryReservationData;
use Hilos\Socket\WebSocket\DTO\WebSocketFrameBinarySignalDTO;
use Hilos\ProtectedMode\ProtectedModeCoordinator;
use Hilos\ProtectedMode\ProtectedModeSyncScheduler;
use Hilos\Cluster\Peer\DTO\PeerPlaceAgentDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicResyncDTO;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Session\PeerPayloadSpan;
use Hilos\Cluster\Peer\Session\PeerPayloadSnapshot;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\RtSyncSink;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Peer\PeerAddress;
use Hilos\Cluster\Peer\PeerCleanup;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerMarkers;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Tls\ClusterTlsConfig;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonDeparture;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\ClientSocketDetacher;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\ReadyWork;
use Hilos\Core\EventLoop\Exception\EventLoopException;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\ClientInterface;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\CommandServer;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Server\ServerInterface;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\Transport\TlsSocketTransport;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestStart;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Socket\MutualTlsFixture;
use Hilos\Tests\Unit\Socket\TlsTestExchange;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;
use Throwable;
use WeakReference;

/** Real native owners leave before their base, even with retained PHP aliases and a failed neighbor. */
final class DaemonManagerNativeRetirementTest extends TestCase
{
    private NativeRetirementManager $manager;
    private EventLoop $loop;
    private MutualTlsFixture $fixture;
    /** @var list<TlsTestExchange> Exchanges whose remote end remains alive through master retirement */
    private array $exchanges = [];
    /** @var list<Socket> Bare opposite ends, closed after the master-owned ends */
    private array $peers = [];
    /** @var list<ClientInterface> Retained client aliases */
    private array $clients = [];
    /** @var list<AbstractServer> Servers with real listener sockets */
    private array $servers = [];
    /** @var list<Socket> Exact client and listener descriptor aliases */
    private array $ownedSockets = [];
    /** @var list<Closure> Escaped callbacks from replaced and current client bindings */
    private array $escaped = [];
    /** @var list<EventBufferEvent> Native aliases retained through client and loop cleanup */
    private array $nativeAliases = [];
    /** @var list<string> Actual client close hooks in observation order */
    private array $closeOrder = [];
    /** @var array<string, mixed> Exact facade values restored after each case */
    private array $previous = [];
    private string|false $enabled;
    private string $log;

    /** @return iterable<string, array{bool, bool}> Completed shutdown and expired original basis, with and without browsers */
    public static function departures(): iterable
    {
        yield 'normal' => [false, true];
        yield 'ceiling' => [true, true];
        yield 'browserless normal' => [false, false];
        yield 'browserless ceiling' => [true, false];
    }

    /**
     * The real run() exit must dispose sockets, not merely remove event bindings.
     * The original shutdown basis is prepared explicitly; no production expiry is awaited.
     *
     * @param bool $ceiling Whether unread client output holds readiness past the original ceiling
     * @param bool $browsers Whether this node owns browser clients
     */
    #[DataProvider('departures')]
    public function testRunRetiresAllCurrentSlots(bool $ceiling, bool $browsers): void
    {
        $writer = null;
        $end = 0;
        $input = null;
        $block = null;
        $master = new UploadMemoryMaster('local');
        $peer = null;
        $this->manager->bootstrap = function () use ($ceiling, $browsers, &$writer, &$end, &$input, &$block, $master, &$peer): void {
            $this->loop = $this->manager->loop();
            $this->populate($browsers);
            foreach ($this->clients as $client) {
                if ($client instanceof PeerLink) {
                    $writer = $client;
                    break;
                }
            }
            $server = array_find($this->servers, static fn ($owner) => $owner instanceof PeerServer);
            $resync = new PeerTopicResyncDTO(PeerTopicName::HostedAgents);
            $span = PeerPayloadSpan::single($resync->toJson(), $resync->getType());
            $cleanup = new ReflectionProperty(PeerServer::class, 'peerCleanup')->getValue($server);
            $snapshot = new PeerPayloadSnapshot($span, $cleanup);
            $block = WeakReference::create($span);
            unset($span);
            $input = WeakReference::create(new ReflectionProperty(PeerLink::class, 'inputChunks')->getValue($writer));
            $append = new ReflectionMethod(PeerLink::class, 'appendReadBytes');
            for ($i = 0; $i <= PeerCleanup::STEPS_PER_TURN * 2; ++$i) {
                $ping = new PeerPingDTO((string)$i);
                $append->invoke($writer, $ping->toJson() . "\n");
                $writer->sendFrame($ping);
            }
            $writer->activate(NodeIdentity::of('remote', 'Remote', NodeRole::Slave, []));
            PeerTestSession::attach($server, $writer);
            $server->setUploadMemoryMaster($master);
            new ReflectionProperty(DaemonManager::class, 'uploadMemory')->setValue($this->manager, $master);
            $pool = new ReflectionProperty(UploadMemoryMaster::class, 'pool')->getValue($master);
            $pool->setLimitBytes(1);
            $reservation = $pool->hold('browser', 'file', 1);
            $pool->publish($reservation->id);
            $receipt = $pool->acceptPending($reservation->requestId, 0, 1);
            $raw = new WebSocketFrameBinarySignalDTO('browser', "\x04filez");
            $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType('frame_binary'), new SignalName('frame_binary'), $raw);
            $envelope = new UploadMemoryReservationData('window', $receipt->id, 1);
            $peer = new ReflectionMethod(UploadMemoryMaster::class, 'peer')->invoke($master, $writer->nodeSession());
            $peer->sendPortion($raw, new PeerSignalDTO('local', 'remote', 'reader', null, $signal, $envelope));
            // The loop is the final reader of both objects, beyond the initial peer finish.
            $this->loop->createReadyWork(static fn () => [$raw, $snapshot]);
            self::assertSame(1, $pool->getUsedBytes());
            self::assertCount(1, new ReflectionProperty(UploadMemoryPeer::class, 'transfers')->getValue($peer));
            $end = $writer->uploadOutboundPosition();
            self::assertFalse($writer->hasRemovedUploadThrough($end));
            $this->manager->handleShutdown();
            new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue(
                $this->manager, microtime(true) - ($ceiling ? 21.0 : 0.0),
            );
            if (!$ceiling) {
                foreach ($this->servers as $server) {
                    foreach ($server->getClients() as $client) {
                        if (!$server instanceof PeerServer || $client === $writer) {
                            $server->dropClient($client);
                        }
                    }
                }
            }
            $this->assertFalse(new ReflectionMethod(DaemonManager::class, 'shouldContinueRunning')->invoke($this->manager));
        };
        $this->assertSame(DaemonDeparture::Stopped, $this->manager->run());
        self::assertSame(0, $master->inspect()['usedBytes']);
        self::assertSame([], new ReflectionProperty(UploadMemoryPeer::class, 'transfers')->getValue($peer));
        self::assertTrue($writer->hasRemovedUploadThrough($end));
        self::assertNull($input->get());
        self::assertNull($block->get());
        $this->assertRetired();
        $this->assertSame($browsers ? ['worker', 'browser'] : ['worker'], $this->closeOrder);
        $this->manager->retire();
        $this->assertRetired();
    }

    public function testRunPreservesTheReadinessFailureAcrossTerminalCleanup(): void
    {
        $failure = new RuntimeException('departure readiness failed');
        $later = false;
        $this->manager->bootstrap = function () use ($failure, &$later): void {
            $server = $this->createStub(ServerInterface::class);
            $server->method('isReadyToShutdown')->willThrowException($failure);
            $server->method('stop')->willThrowException(new RuntimeException('later stop failure'));
            $this->manager->registerServer($server);
            $peers = $this->peerServer();
            $this->manager->registerServer($peers);
            $peers->continuePeerCleanup(static function () use (&$later): bool {
                $later = true;
                return false;
            });
            $this->manager->handleShutdown();
        };
        try {
            $this->manager->run();
            self::fail('expected readiness failure');
        } catch (RuntimeException $raised) {
            self::assertSame($failure, $raised);
        }
        self::assertTrue($later);
    }

    public function testRunPrefersTheOriginalWriterEntropyFailureAfterRetiringNeighbors(): void
    {
        $network = new ScriptedPeerNetwork();
        try {
            $network->addNode('a');
            $network->addNode('b');
            $network->addNode('c');
            $network->link('b', 'a');
            $network->link('c', 'a');
            $network->run();
            $server = $network->server('a');
            $held = $server->uploadSessionToNode('b');
            $silent = $held->link();
            $neighbor = $server->uploadSessionToNode('c')->link();
            $entropy = new RandomException('Entropy unavailable while retiring a silent writer');
            $failure = new RuntimeException('Departure readiness failed before retirement');
            $sink = $this->createMock(RtSyncSink::class);
            $sink->expects(self::once())->method('noteNodeUnreachable')->with('b')->willThrowException($entropy);
            $readiness = $this->createMock(ServerInterface::class);
            $retired = false;
            $readiness->expects(self::once())->method('isReadyToShutdown')->willReturnCallback(
                static function () use ($server, $silent, $failure, &$retired): never {
                    Closure::bind(function (): void {
                        $this->lastHeardAt -= $this->linkTimeoutSec;
                        $this->onTick();
                    }, $silent, PeerLink::class)();
                    $server->continuePeerCleanup(static function () use (&$retired): bool {
                        $retired = true;
                        return false;
                    });
                    throw $failure;
                },
            );
            $readiness->expects(self::once())->method('stop')->willThrowException(new RuntimeException('An earlier retirement step failed'));
            $this->manager->bootstrap = function () use ($network, $readiness, $sink): void {
                $this->loop = $this->manager->loop();
                $this->manager->registerServer($readiness);
                $network->registerMaster('a', $this->manager);
                Hilos::$cluster->registerRtSyncSink($sink);
                $this->manager->handleShutdown();
                new ReflectionProperty(DaemonManager::class, 'shutdownStartTime')->setValue($this->manager, microtime(true));
            };

            $raised = null;
            try {
                $network->within('a', $this->manager->run(...));
            } catch (Throwable $caught) {
                $raised = $caught;
            }
            self::assertSame(PeerSessionEndReason::Silence, $held->session->endReason());
            self::assertNull($silent->getSocket());
            self::assertNull($neighbor->getSocket());
            self::assertSame([], $server->getClients());
            self::assertTrue($retired);
            self::assertSame($entropy, $raised);
        } finally {
            $network->close();
        }
    }

    public function testDirectPeerStopPreservesPreliminaryDetachFailureAndTriesTheOtherOwners(): void
    {
        $server = $this->server($this->peerServer());
        $link = new PeerLink($socket = $this->pair(), $server, NodeIdentity::of('local', 'Local', NodeRole::Slave, []),
            false, new PlainSocketTransport($socket));
        $this->slot($server, $link);
        $failure = new RuntimeException('protected-mode detach failed');
        $scheduler = $this->createStubForIntersectionOfInterfaces([ProtectedModeCoordinator::class, ProtectedModeSyncScheduler::class]);
        $attempts = 0;
        $scheduler->method('retireSlaveSync')->willReturnCallback(static function () use ($failure, &$attempts): never {
            ++$attempts;
            throw $failure;
        });
        new ReflectionProperty(PeerServer::class, 'protectedMode')->setValue($server, $scheduler);
        $released = false;
        $server->continuePeerCleanup(static fn () => throw new RuntimeException('late release failure'));
        $server->continuePeerCleanup(static function () use (&$released): bool {
            $released = true;
            return false;
        });
        try {
            $server->stop();
            self::fail('expected preliminary detach failure');
        } catch (RuntimeException $raised) {
            self::assertSame($failure, $raised);
        } finally {
            new ReflectionProperty(PeerServer::class, 'protectedMode')->setValue($server, null);
        }
        self::assertSame(1, $attempts);
        self::assertTrue($released);
        self::assertNull($link->getSocket());
        self::assertNull($server->getSocket());
    }

    public function testThrowingCloseStillRetiresNeighborsAndDiscardsItsNewEffect(): void
    {
        $server = $this->server(new HttpServer('127.0.0.1', 0));
        $failure = new RuntimeException('close neighbor failed');
        $effect = null;
        $closed = 0;
        $client = new NativeRetirementHttpClient($this->pair(), function () use (&$effect, &$closed, $failure): void {
            ++$closed;
            SignalDispatcherFixture::queue($this->manager,
                static function (): Generator {
                    for ($step = 0; $step < 1000; ++$step) {
                        yield;
                    }
                });
            $state = SignalDispatcherFixture::owner($this->manager)->retainedState();
            $effect = $state->effects[key($state->effects)];
            try {
                $this->manager->arm();
                $this->fail('a terminal callback rearmed the role');
            } catch (EventLoopException) {
                // Retirement has already closed this role lifetime.
            }
            throw $failure;
        });
        $this->slot($server, $client);
        $this->populate(true);
        $peers = array_find($this->servers, static fn ($owner) => $owner instanceof PeerServer);
        $peers->continuePeerCleanup(static fn () => throw new RuntimeException('later release failed'));
        $released = false;
        $peers->continuePeerCleanup(static function () use (&$released): bool {
            $released = true;
            return false;
        });
        $caught = null;
        try {
            $this->manager->retire();
        } catch (Throwable $actual) {
            $caught = $actual;
        }
        $this->assertSame($failure, $caught);
        $this->assertSame(1, $closed);
        self::assertTrue($released);
        $this->assertNotNull($effect);
        $this->assertFalse($effect->hasWork(), 'the effect created after client close must be canceled too');
        $this->assertNull(SignalDispatcherFixture::owner($this->manager)->retainedState());
        $this->assertRetired();
        $this->manager->retire();
        $this->assertSame(1, $closed, 'a failed onClose is never replayed');
        $this->manager->lateAccept($server);
        $late = new HttpClient($this->pair());
        $this->slot($server, $late);
        $this->assertNull($late->getSocket(), 'a terminal callback cannot revive a client slot');
        $this->assertFalse($this->loop->hasReadyWork());
    }

    /**
     * The master goes while a link's socket refuses its detach: the node's session is retired all the
     * same, so the turn that waited behind its RT write is surrendered and the waits for the stream's
     * answers end, while the link keeps its socket and what its FIFO holds until it really closes.
     *
     * @param bool $masterRetire Whether the whole master retires, or its peer server stops alone
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testPeerDetachRefusalStillRetiresTheSessionWithItsUnsentTurns(bool $masterRetire): void
    {
        $server = $this->server($this->peerServer());
        $socket = $this->pair();
        $link = new PeerLink($socket, $server, NodeIdentity::of('local', 'Local', NodeRole::Slave, []), false, new PlainSocketTransport($socket));
        $this->slot($server, $link);
        $remote = NodeIdentity::of('remote', 'Remote', NodeRole::Slave, []);
        new ReflectionProperty(PeerLink::class, 'remoteStart')->setValue($link, PeerTestStart::SAME);
        new ReflectionProperty(PeerLink::class, 'sessionPlan')
            ->setValue($link, $server->planAcceptedSession($remote->nodeId, PeerTestStart::SAME, null));
        $server->registerCandidate($link, $remote);
        $server->activateCandidate($link, $remote);
        $held = $link->nodeSession();
        self::assertNotNull($held);
        while ($link->hasPendingWrite()) {
            $link->write();
        }
        [$pool, $raw] = $this->trackOutgoingByte($server, $link);
        unset($raw);
        $server->setRtSyncStreamWake(static function (): void {});
        $channel = $held->rtSyncStream();
        $channel->send(new RtSyncCreatedSignalData('orders', 'row', []), 'local');
        $position = $held->session->nextPosition();
        $link->sendFrame(new PeerPlaceAgentDTO('waiting', null, new PlacementId('local', 1, 1)));
        self::assertSame($position + 1, $held->session->nextPosition());
        $outstanding = new ReflectionProperty($held->session, 'outstanding');
        self::assertNotNull($outstanding->getValue($held->session));
        $answered = false;
        $held->afterRtWritesAnswered(static function () use (&$answered): void { $answered = true; });
        $end = $link->uploadOutboundPosition();
        self::assertGreaterThan(0, $end);
        $failure = new RuntimeException('watch still registered');
        $detacher = $this->createStub(ClientSocketDetacher::class);
        $detacher->method('detachClientSocket')->willThrowException($failure);
        $server->setClientSocketDetacher($detacher);
        try {
            $masterRetire ? $this->manager->retire() : $server->stop();
            self::fail('Expected the refused detach');
        } catch (RuntimeException $raised) {
            self::assertSame($failure, $raised);
        } finally {
            $server->setClientSocketDetacher($this->manager);
        }
        self::assertSame($socket, $link->getSocket());
        self::assertTrue(socket_getsockname($socket, $address));
        self::assertSame([$link], array_values($server->getClients()));
        self::assertNull($outstanding->getValue($held->session), 'The numbered backlog is surrendered with its session');
        self::assertTrue($answered, 'The waits end with the session, whatever became of the socket');
        self::assertFalse($link->hasRemovedUploadThrough($end));
        self::assertSame(1, $pool->getUsedBytes());
        self::assertFalse(new ReflectionProperty($server, 'peerCleanup')->getValue($server)->hasPending());
        $server->dropClient($link);
        self::assertTrue($link->hasRemovedUploadThrough($end));
        self::assertSame(0, $pool->getUsedBytes());
    }

    public function testInlineTerminalCleanupReleasesTheLastRawTransferReference(): void
    {
        $server = $this->server($this->peerServer());
        $socket = $this->pair();
        $link = new PeerLink($socket, $server, NodeIdentity::of('local', 'Local', NodeRole::Slave, []), false, new PlainSocketTransport($socket));
        $this->slot($server, $link);
        $link->activate(NodeIdentity::of('remote', 'Remote', NodeRole::Slave, []));
        PeerTestSession::attach($server, $link);
        [$pool, $raw] = $this->trackOutgoingByte($server, $link);
        $end = $link->uploadOutboundPosition();
        $held = WeakReference::create($raw);
        $steps = [static function () use ($server, $link, $raw, $end, $pool): bool {
            $server->stop();
            self::assertNull($link->getSocket());
            self::assertTrue($link->hasRemovedUploadThrough($end));
            self::assertSame(1, $pool->getUsedBytes());
            return false;
        }];
        unset($raw);
        $server->startPeerCleanup(array_pop($steps));
        self::assertNull($held->get());
        self::assertSame(0, $pool->getUsedBytes());
    }

    /**
     * @param PeerServer $server Master accounting for the source byte
     * @param PeerLink $link Writer whose removal position guards its receipt
     * @return array{UploadMemoryPool, WebSocketFrameBinarySignalDTO} Source pool and the last live raw reference
     */
    private function trackOutgoingByte(PeerServer $server, PeerLink $link): array
    {
        $master = new UploadMemoryMaster('local');
        $server->setUploadMemoryMaster($master);
        $pool = new ReflectionProperty($master, 'pool')->getValue($master);
        $pool->setLimitBytes(1);
        $reservation = $pool->hold('browser', 'file', 1);
        $pool->publish($reservation->id);
        $receipt = $pool->acceptPending($reservation->requestId, 0, 1);
        $raw = new WebSocketFrameBinarySignalDTO('browser', "\x04filez");
        $signal = new SignalDTO(new SignalSource(SignalSource::WEBSOCKET), new SignalType('frame_binary'), new SignalName('frame_binary'), $raw);
        $peer = new ReflectionMethod($master, 'peer')->invoke($master, $link->nodeSession());
        $envelope = new UploadMemoryReservationData('window', $receipt->id, 1);
        $peer->sendPortion($raw, new PeerSignalDTO('local', 'remote', 'reader', null, $signal, $envelope));
        new ReflectionMethod(PeerLink::class, 'fillOutboundBuffer')->invoke($link);
        $peer->receive(new PeerUploadAcceptedDTO($receipt->id));
        return [$pool, $raw];
    }

    public function testFailedDetachKeepsItsDescriptorOpenWhileOtherClientsLeave(): void
    {
        $server = $this->server(new HttpServer('127.0.0.1', 0));
        $client = new NativeRetirementHttpClient($this->pair());
        $this->slot($server, $client);
        $socket = $client->getSocket();
        $client->refuseDetach = true;
        $this->slot($server, new HttpClient($this->pair()));
        try {
            $this->manager->retire();
            $this->fail('a failed retirement must be reported');
        } catch (RuntimeException $failure) {
            $this->assertSame('detach refused', $failure->getMessage());
        }
        $this->assertSame($socket, $client->getSocket());
        $this->assertTrue(socket_getsockname($socket, $address));
        $this->assertSame([$client], array_values($server->getClients()));
        $this->assertSame(0, $this->loop->registeredCount());
        $client->refuseDetach = false;
        $server->dropClient($client);
    }

    public function testThrowingOwnerDetachDoesNotSkipIndependentListenersOrClients(): void
    {
        $this->populate(true);
        $workers = $this->servers[0];
        $this->assertInstanceOf(NativeRetirementWorkers::class, $workers);
        $failure = new RuntimeException('worker owner detach failed');
        $workers->detachFailure = $failure;
        $caught = null;
        try {
            $this->manager->retire();
        } catch (Throwable $actual) {
            $caught = $actual;
        }
        $this->assertSame($failure, $caught);
        $this->assertRetired();
        $workers->detachFailure = null;
    }

    public function testTerminalCeilingCancelsPendingRawDialBeforeClosingItsSocket(): void
    {
        $listener = $this->fixture->listen();
        socket_getsockname($listener, $host, $port);
        $server = $this->peerServer();
        new ReflectionProperty(PeerServer::class, 'seeds')->setValue($server,
            [new PeerAddress($host, $port)]);
        $this->manager->registerServer($server);
        $this->servers[] = $server;
        $server->attachEventLoop($this->loop);
        $this->loop->tick();
        $dial = new ReflectionProperty(PeerServer::class, 'seedDials')->getValue($server)[0];
        $socket = $dial->socket;
        $this->assertNotNull($socket);
        $this->assertTrue($dial->connecting);
        $this->assertGreaterThan(0, $this->loop->registeredCount());
        $this->manager->retire();
        $this->assertNull($dial->socket);
        $this->assertNull($dial->ready);
        $this->assertNull($dial->timer);
        $this->assertSame(0, $this->loop->registeredCount());
        $this->assertClosed($socket);
        $this->loop->tick();
        $this->assertSame([], $server->getClients());
    }

    protected function setUp(): void
    {
        $this->previous = ['env' => Hilos::$env, 'sr' => Hilos::$sr, 'rt' => Hilos::$rt, 'cluster' => Hilos::$cluster];
        $this->enabled = getenv('CLUSTER_ENABLED');
        putenv('CLUSTER_ENABLED=false');
        Hilos::$env = new EnvAccessor();
        Hilos::$rt = null;
        Hilos::$cluster = null;
        $this->fixture = new MutualTlsFixture();
        $this->manager = new NativeRetirementManager();
        $this->loop = new EventLoop();
        $this->manager->seedLoop($this->loop);
        $this->log = (string)tempnam(sys_get_temp_dir(), 'hilos-retirement-');
        Logger::setLogFile($this->log);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            if ($client instanceof NativeRetirementHttpClient) {
                $client->refuseDetach = false;
                $client->closed = null;
            }
            $client->close();
        }
        foreach ($this->servers as $server) {
            if ($server instanceof WorkerServer || $server instanceof PeerServer) {
                $server->detachEventLoop();
            }
            if ($server->getSocket() !== null) {
                $this->loop->unregister($server->getSocket());
                $server->stop();
            }
        }
        foreach ($this->exchanges as $exchange) {
            $exchange->close();
        }
        $this->loop->cleanup();
        foreach ($this->peers as $socket) {
            socket_close($socket);
        }
        $this->fixture->close();
        Logger::resetLogFile();
        unlink($this->log);
        foreach ($this->previous as $field => $value) {
            Hilos::$$field = $value;
        }
        putenv($this->enabled === false ? 'CLUSTER_ENABLED' : 'CLUSTER_ENABLED=' . $this->enabled);
    }

    /** @param bool $browsers Whether to include a real upgraded TLS browser */
    private function populate(bool $browsers): void
    {
        $workers = $this->server(new NativeRetirementWorkers($this->manager->agents()));
        $workers->attachEventLoop($this->loop);
        $worker = new NativeRetirementWorker($this->pair(), $this->manager->agents(), $workers);
        $worker->closed = function (): void { $this->closeOrder[] = 'worker'; };
        $this->slot($workers, $worker);
        $commands = $this->server(new CommandServer('127.0.0.1', 0));
        $this->slot($commands, new CommandClient($this->pair(), $commands));
        $http = $this->server(new HttpServer('127.0.0.1', 0));
        $this->slot($http, new HttpClient($this->pair()));
        $peers = $this->server($this->peerServer());
        foreach ([false, true] as $dialer) {
            $socket = $this->pair();
            $this->slot($peers, new PeerLink($socket, $peers,
                NodeIdentity::of('local', 'Local', NodeRole::Slave, []), $dialer, new PlainSocketTransport($socket)));
        }
        $exchange = $this->tlsExchange();
        $link = new PeerLink($exchange->sockets['accepting'], $peers,
            NodeIdentity::of('local', 'Local', NodeRole::Slave, []), false, $exchange->transports['accepting']);
        $this->slot($peers, $link, false);
        $exchange->bindClient('accepting', $link);
        if (!$browsers) {
            return;
        }
        $exchange = $this->tlsExchange();
        $browserServer = $this->server(new NativeRetirementBrowsers('127.0.0.1', 0));
        $browser = new NativeRetirementBrowser($exchange->sockets['accepting'], $exchange->transports['accepting']);
        $browser->closed = function () use ($worker): void {
            $this->assertNull($worker->getSocket(), 'the worker connection leaves before the browser');
            $this->closeOrder[] = 'browser';
        };
        // Both managers may retain aliases, but this transport remains on its original native base.
        $this->slot($browserServer, $browser, false);
        $exchange->bindClient('accepting', $browser);
        $exchange->transports['dialing']->write("GET / HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: MDEyMzQ1Njc4OWFiY2RlZg==\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $exchange->runUntil(fn(): bool => str_contains($exchange->received['dialing'], '101 Switching Protocols'));
        $this->assertSame([], $exchange->failures);
        $this->assertNotSame('', $browser->acceptKey);
    }

    /** @return TlsTestExchange Handshaked real TLS whose native aliases outlive retirement */
    private function tlsExchange(): TlsTestExchange
    {
        $authority = $this->fixture->issueAuthority('Retirement');
        $exchange = new TlsTestExchange($this->fixture, $this->fixture->issueNode('server', $authority),
            $this->fixture->issueNode('caller', $authority), null, $this->fixture->trustFile($authority));
        $this->exchanges[] = $exchange;
        $exchange->handshake();
        $this->assertSame([], $exchange->failures);
        $this->nativeAliases[] = new ReflectionProperty(TlsSocketTransport::class, 'event')->getValue($exchange->transports['accepting']);
        return $exchange;
    }

    /** @return PeerServer Actual listener and dial owner on a browserless slave */
    private function peerServer(): PeerServer
    {
        $authority = $this->fixture->issueAuthority('Peer retirement');
        $server = new PeerServer('127.0.0.1', 0, NodeIdentity::of('local', 'Local', NodeRole::Slave, []), [],
            new ClusterTlsConfig($this->fixture->issueNode('local', $authority), $this->fixture->trustFile($authority)),
            new PeerMarkers([], []));
        $server->prepareTlsContexts();
        return $server;
    }

    /**
     * @template T of AbstractServer
     * @param T $server Listener whose native READ watch belongs to the master
     * @return T Registered running listener
     */
    private function server(AbstractServer $server): AbstractServer
    {
        $this->servers[] = $server;
        $this->manager->registerServer($server);
        $server->start();
        $this->ownedSockets[] = $server->getSocket();
        $this->loop->registerRead($server->getSocket(), static function (): void {});
        return $server;
    }

    /**
     * @param AbstractServer $server Actual client roster owner
     * @param ClientInterface $client Socket/protocol owner
     * @param bool $bind Whether this client uses the master's loop instead of its existing TLS base
     */
    private function slot(AbstractServer $server, ClientInterface $client, bool $bind = true): void
    {
        $this->clients[] = $client;
        $this->ownedSockets[] = $client->getSocket();
        new ReflectionMethod($server, 'addClient')->invoke($server, $client);
        if ($bind) {
            $this->manager->bind($server, $client);
            if ($client->getSocket() === null) {
                return;
            }
            $work = new ReflectionProperty(AbstractClient::class, 'readyWork')->getValue($client);
            $this->escaped[] = new ReflectionProperty(ReadyWork::class, 'callback')->getValue($work);
            $this->manager->bind($server, $client);
            $this->assertTrue($work->isClosed());
        }
    }

    /** @return Socket Nonblocking master end, whose opposite end remains open */
    private function pair(): Socket
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        socket_set_nonblock($pair[0]);
        socket_set_nonblock($pair[1]);
        $this->peers[] = $pair[1];
        return $pair[0];
    }

    private function assertRetired(): void
    {
        foreach ($this->ownedSockets as $socket) {
            $this->assertClosed($socket);
        }
        foreach ($this->nativeAliases as $native) {
            $this->assertSame(0, $native->getEnabled(), 'a retained native alias has no live transport watch');
        }
        foreach ($this->clients as $client) {
            $this->assertNull($client->getSocket());
            $transport = new ReflectionProperty(AbstractClient::class, 'transport')->getValue($client);
            if ($transport instanceof TlsSocketTransport) {
                $this->assertNull(new ReflectionProperty(TlsSocketTransport::class, 'event')->getValue($transport));
            }
        }
        foreach ($this->servers as $server) {
            $this->assertSame([], $server->getClients());
            $this->assertNull($server->getSocket());
            $this->assertFalse($server->isRunning());
        }
        $this->assertSame(0, $this->loop->registeredCount());
        $this->assertFalse($this->loop->hasReadyWork());
        foreach ($this->escaped as $callback) {
            $callback();
        }
        $this->loop->tick();
        $this->assertFalse($this->loop->hasReadyWork());
    }

    /** @param Socket $socket Descriptor alias whose owner has closed it */
    private function assertClosed(Socket $socket): void
    {
        try {
            socket_getsockname($socket, $address);
            $this->fail('a retired descriptor is still open');
        } catch (Error $failure) {
            $this->assertStringContainsString('closed', $failure->getMessage());
        }
    }
}

/** Runs the real terminal branch without starting workers or installing process-global handlers. */
final class NativeRetirementManager extends DaemonManager
{
    public ?Closure $bootstrap = null;

    /** @param EventLoop $loop Existing native test base */
    public function seedLoop(EventLoop $loop): void
    {
        $this->eventLoop = $loop;
    }

    /** @return EventLoop Actual base created by run() */
    public function loop(): EventLoop
    {
        return $this->eventLoop;
    }

    /** @return AgentManagerDaemon Real source and reader-interest owner */
    public function agents(): AgentManagerDaemon
    {
        return $this->agentManagerDaemon;
    }

    /**
     * @param ServerInterface $server Actual roster owner
     * @param ClientInterface $client Actual client
     */
    public function bind(ServerInterface $server, ClientInterface $client): void
    {
        $this->registerClientSocket($server, $client);
    }

    public function retire(): void
    {
        new ReflectionMethod(DaemonManager::class, 'retireNativeOwners')->invoke($this);
    }

    public function arm(): void
    {
        $this->armRoleTickAt(hrtime(true) / 1e9 + 60);
    }

    /** @param ServerInterface $server Already closed entrance */
    public function lateAccept(ServerInterface $server): void
    {
        $this->onServerAccept($server, null);
    }

    protected function setupErrorHandling(): void
    {
    }

    protected function setupSignalHandlers(): void
    {
    }

    protected function processEventLoop(): void
    {
        $bootstrap = $this->bootstrap;
        $this->bootstrap = null;
        $bootstrap?->__invoke();
    }

    /** @return SignalRouter Original real FIFO */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /** @return AgentManagerDaemon Real source facts without a project agent factory */
    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new NativeRetirementAgents();
    }
}

/** Holds real worker clients and native queues, with no OS worker needed for socket retirement. */
final class NativeRetirementWorkers extends WorkerServer
{
    public ?Throwable $detachFailure = null;

    /** @param AgentManagerDaemon $agents Existing real worker roster */
    public function __construct(AgentManagerDaemon $agents)
    {
        $this->host = '127.0.0.1';
        $this->port = 0;
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($this, $agents);
        foreach (['minRegular', 'minMonopolistic', 'maxRegular'] as $field) {
            new ReflectionProperty(WorkerServer::class, $field)->setValue($this, 0);
        }
    }

    protected function onStart(): void
    {
    }

    public function detachEventLoop(): void
    {
        parent::detachEventLoop();
        if ($this->detachFailure !== null) {
            throw $this->detachFailure;
        }
    }
}

/** Real browser listener; direct accepted clients are installed by the fixture. */
final class NativeRetirementBrowsers extends WebSocketServer
{
    protected function onStart(): void
    {
    }

    /**
     * @param Socket $socket Accepted descriptor
     * @return WebSocketClientInterface Native protocol owner
     */
    protected function onCreateClient($socket): WebSocketClientInterface
    {
        return new NativeRetirementBrowser($socket);
    }
}

/** Retains the actual upgrade, native liveness timer and connection-close publication. */
final class NativeRetirementBrowser extends WebSocketClient
{
    public ?Closure $closed = null;

    protected function onClose(): void
    {
        parent::onClose();
        $this->closed?->__invoke();
    }

    /**
     * @param array<string, string> $headers Upgrade headers
     * @param string $acceptKey New identity
     * @param array<string, string> $cookies Browser cookies
     * @param ?string $clientIp Observed peer
     * @param RequestQueryParams $queryParams Request parameters
     */
    protected function onHandshake(array $headers, string $acceptKey, array $cookies, ?string $clientIp, RequestQueryParams $queryParams): void
    {
    }
}

/** Observes actual worker source cleanup before the browser's close hook. */
final class NativeRetirementWorker extends WorkerClient
{
    public ?Closure $closed = null;

    protected function onClose(): void
    {
        parent::onClose();
        $this->closed?->__invoke();
    }
}

/** A real HTTP transport whose departure may refuse after FD retirement. */
final class NativeRetirementHttpClient extends HttpClient
{
    public bool $refuseDetach = false;

    /**
     * @param Socket $socket Real socket
     * @param ?Closure(): void $closed Additional departure bookkeeping
     */
    public function __construct(Socket $socket, public ?Closure $closed = null)
    {
        parent::__construct($socket);
    }

    public function detachEventLoop(): void
    {
        if ($this->refuseDetach) {
            throw new RuntimeException('detach refused');
        }
        parent::detachEventLoop();
    }

    protected function onClose(): void
    {
        parent::onClose();
        $this->closed?->__invoke();
    }
}

/** No project agent is needed to observe actual transport and source disposal. */
final class NativeRetirementAgents extends AgentManagerDaemon
{
    /**
     * @param string $agentType Unused type
     * @param ?string $agentIndex Unused index
     * @return AgentDaemonInterface Never returned
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('retirement starts no agent');
    }
}
