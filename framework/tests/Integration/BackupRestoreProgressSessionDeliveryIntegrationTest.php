<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Backup\Agent\BackupAgent;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupStatus;
use Hilos\Backup\RestorePhase;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\State\Item\RestoreRuntime as StateRestoreRuntime;
use Hilos\Runtime\View\Item\RestoreRuntime;
use Hilos\Socket\Client\Interface\WebSocketClientInterface;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Socket;

/**
 * Where a restore's progress is delivered: to the browser SESSION that asked, and to nothing else
 * (HIL-655).
 *
 * The address exists because the socket the operation was started from does not survive it. A
 * reload mints a new accept key, a second tab was never named at all, and the registry that would
 * translate either back into a person is written by an agent the freeze has stopped - so under a
 * restore the master's own connection list is the only thing that still knows who is who. What is
 * pinned here is that whole road, end to end: the frame an agent addresses to a session
 * ({@see AbstractAgent::sendToSession()}), the destination the router derives from it, and the
 * master's fan-out matching it against the hash each connection carried in on its 101.
 *
 * The connections are real ones, driven through the real handshake with a real cookie, because the
 * hash under test is the one that handshake computes. A double that simply held a string beside a
 * fake client would prove that two strings can be compared.
 */
final class BackupRestoreProgressSessionDeliveryIntegrationTest extends TestCase
{
    /** Session cookie of the browser that asked for the restore, in the minted token form. */
    private const string INITIATOR_SESSION_TOKEN = '0123456789abcdef0123456789abcdef';

    /** Session cookie of another browser watching the same node, same form and a different value. */
    private const string STRANGER_SESSION_TOKEN = 'fedcba9876543210fedcba9876543210';

    private const string BACKUP_ID = '2026-08-24_11-00-00';

    private const string FAILURE_REASON = 'the archive checksum did not match';

    private ?SignalRouter $previousSignalRouter = null;

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;

        Hilos::$sr = new SignalRouter();
        Hilos::$env = new EnvAccessor();
        putenv('HILOS_BUILD_TIMESTAMP=1');
        putenv('HILOS_SESSION_COOKIE_NAME=hilos_session_token');
        putenv('APP_ENV=test');
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$env = $this->previousEnv;
        Hilos::$rt = null;
        putenv('HILOS_BUILD_TIMESTAMP');
        putenv('HILOS_SESSION_COOKIE_NAME');
        putenv('APP_ENV');

        parent::tearDown();
    }

    /**
     * The scenario the leaf was written from: the admin who started the restore has the tab they
     * started it from AND the one they opened (or reloaded into) while it ran. Both are the same
     * browser, and the second is the one the old address could not reach.
     */
    public function testEveryConnectionOfTheInitiatorSessionIsToldHowTheRestoreIsGoing(): void
    {
        $manager = new RestoreProgressDeliveryTestManager();
        $server = $manager->addWebSocketServer();
        $started = $server->connect(self::INITIATOR_SESSION_TOKEN);
        $reloaded = $server->connect(self::INITIATOR_SESSION_TOKEN);
        $server->forgetHandshakeBytes();

        $this->queueProgress(RestorePhase::IMPORTING);
        $manager->dispatch();
        $server->drainDeliveries();

        foreach ([$started, $reloaded] as $probe) {
            $frame = json_decode($this->deliveredFrame($probe), true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($frame);
            $this->assertSame(HilosSignalConstants::BACKUP_RESTORE_PROGRESS, $frame['type'] ?? null);
            $this->assertSame(self::BACKUP_ID, $frame['data']['backupId'] ?? null);
            $this->assertSame('importing', $frame['data']['phase'] ?? null);
            $this->assertSame('2026-08-24T11:00:00.000000Z', $frame['data']['startedAt']);
            $this->assertSame('2026-08-24T11:01:00.123456Z', $frame['data']['phaseStartedAt']);
            $this->assertNull($frame['data']['finishedAt']);
        }
    }

    /**
     * The other half, and the one that makes the address worth having: a session is not a
     * broadcast. Another admin looking at the same shuttered node is told nothing about a run that
     * is not theirs - and neither is a visitor whose browser carries no session the freeze could
     * name.
     */
    public function testNoOtherBrowserOnTheNodeHearsAboutIt(): void
    {
        $manager = new RestoreProgressDeliveryTestManager();
        $server = $manager->addWebSocketServer();
        $server->connect(self::INITIATOR_SESSION_TOKEN);
        $stranger = $server->connect(self::STRANGER_SESSION_TOKEN);
        $server->forgetHandshakeBytes();

        $this->queueProgress(RestorePhase::IMPORTING);
        $manager->dispatch();
        $server->drainDeliveries();

        $this->assertSame('', $stranger->outboundBytes());
    }

    /**
     * The outcome rides the same address as the phases before it, which is what lets a tab that
     * only ever saw the shuttered screen say how the run ended rather than going quiet.
     */
    public function testTheOutcomeTravelsToTheSameSession(): void
    {
        $manager = new RestoreProgressDeliveryTestManager();
        $server = $manager->addWebSocketServer();
        $watching = $server->connect(self::INITIATOR_SESSION_TOKEN);
        $server->forgetHandshakeBytes();

        $this->queueProgress(RestorePhase::FAILED, self::FAILURE_REASON);
        $manager->dispatch();
        $server->drainDeliveries();

        $frame = json_decode($this->deliveredFrame($watching), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($frame);
        $this->assertSame('error', $frame['data']['outcome'] ?? null);
        $this->assertSame(self::FAILURE_REASON, $frame['data']['failureReason'] ?? null);
        $this->assertSame('2026-08-24T11:00:00.000000Z', $frame['data']['startedAt']);
        $this->assertSame('2026-08-24T11:01:00.123456Z', $frame['data']['phaseStartedAt']);
        $this->assertSame('2026-08-24T11:02:00.654321Z', $frame['data']['finishedAt']);
    }

    public function testSendsTheRestoreProgressWireContract(): void
    {
        WireContract::read('frame/backup_restore_progress.json')->prove([
            'importing' => function (WireContractCase $case): void {
                $case->assertSent($this->deliverProgress(RestorePhase::IMPORTING));
            },
            'failed' => function (WireContractCase $case): void {
                $case->assertSent($this->deliverProgress(RestorePhase::FAILED, self::FAILURE_REASON));
            },
        ]);
    }

    /**
     * Delivers the first progress frame on a fresh initiator connection.
     *
     * @param RestorePhase $phase Restore phase the frame reports
     * @param ?string $failureReason Why the run failed, or null while it is still going
     * @return string Application signal JSON delivered by the daemon
     */
    private function deliverProgress(RestorePhase $phase, ?string $failureReason = null): string
    {
        $manager = new RestoreProgressDeliveryTestManager();
        $server = $manager->addWebSocketServer();
        $watching = $server->connect(self::INITIATOR_SESSION_TOKEN);
        $server->forgetHandshakeBytes();

        $this->queueProgress($phase, $failureReason);
        $manager->dispatch();
        $server->drainDeliveries();

        return $this->deliveredFrame($watching);
    }

    /**
     * Has {@see BackupAgent} send a prepared restore snapshot to the initiator's session. The
     * worker JSON crosses a real socket into WorkerClient before the master dispatches it.
     *
     * @param RestorePhase $phase Restore phase the frame reports
     * @param ?string $failureReason Why the run failed, or null while it is still going
     */
    private function queueProgress(RestorePhase $phase, ?string $failureReason = null): void
    {
        $runtime = new RestoreRuntime(StateRestoreRuntime::fromRow([
            StateRestoreRuntime::running => $failureReason === null,
            StateRestoreRuntime::backupId => self::BACKUP_ID,
            StateRestoreRuntime::scope => BackupScope::FULL->value,
            StateRestoreRuntime::phase => $phase->value,
            StateRestoreRuntime::phaseStartedAt => '2026-08-24T11:01:00.123456Z',
            StateRestoreRuntime::startedAt => '2026-08-24T11:00:00.000000Z',
            StateRestoreRuntime::finishedAt => $failureReason === null ? null : '2026-08-24T11:02:00.654321Z',
            StateRestoreRuntime::outcome => $failureReason === null ? null : BackupStatus::ERROR->value,
            StateRestoreRuntime::failureReason => $failureReason,
            StateRestoreRuntime::estimatedSeconds => null,
            StateRestoreRuntime::rehydrateComplete => false,
            StateRestoreRuntime::rehydrateProblems => [],
            StateRestoreRuntime::databaseTouched => true,
        ]));
        new ReflectionMethod(BackupAgent::class, 'sendRestoreProgress')->invoke(
            new BackupAgent(),
            $runtime,
            'accept-initiator',
            StateProtectedModeRuntime::hashSessionToken(self::INITIATOR_SESSION_TOKEN),
        );
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        $pair = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        try {
            foreach ($pair as $socket) {
                $this->assertTrue(socket_set_nonblock($socket));
            }
            $receiver = new WorkerClient(
                $pair[1],
                new RestoreProgressDeliveryTestAgentManagerDaemon(),
                new RestoreProgressDeliveryTestWorkerServer(),
            );
            $bytes = new WorkerAgentMessageDTO(null, $signal)->toJson() . "\n";
            $this->assertSame(strlen($bytes), socket_write($pair[0], $bytes));
            $receiver->read();
        } finally {
            foreach ($pair as $socket) {
                socket_close($socket);
            }
        }
    }

    /**
     * Reads the JSON the dispatch and delivery passes wrote to this connection.
     *
     * @param WebSocketClientTestProbe $probe Connection to read the delivery off
     * @return string Application signal JSON inside the WebSocket frame
     */
    private function deliveredFrame(WebSocketClientTestProbe $probe): string
    {
        $bytes = $probe->outboundBytes();
        $this->assertNotSame('', $bytes, 'Nothing was written to this connection');

        $lengthByte = ord($bytes[1]);
        $headerLength = $lengthByte === 126 ? 4 : 2;
        $payloadLength = $lengthByte === 126 ? unpack('n', substr($bytes, 2, 2))[1] : $lengthByte;

        return substr($bytes, $headerLength, $payloadLength);
    }
}

/**
 * Daemon manager standing on a websocket server and advancing its finite ready dispatch work.
 */
final class RestoreProgressDeliveryTestManager extends DaemonManager
{
    /**
     * Registers the stand-in websocket server the fan-out writes to.
     *
     * @return RestoreProgressDeliveryTestServer The registered stand-in, for arranging the case
     */
    public function addWebSocketServer(): RestoreProgressDeliveryTestServer
    {
        // The dispatch pass is the master's, and it does not run without the worker link it
        // normally stands on; the browser server is what this file is about.
        $this->registerServer(new RestoreProgressDeliveryTestWorkerServer());
        $server = new RestoreProgressDeliveryTestServer();
        $this->registerServer($server);

        return $server;
    }

    /**
     * Finishes the master's ready portions before the fixture reads the exact socket delivery.
     */
    public function dispatch(): void
    {
        $dispatch = Closure::bind(
            static function (DaemonManager $manager): void {
                do {
                    $manager->dispatchSignals();
                } while ($manager->hasRunnableSignalDispatch());
            },
            null,
            DaemonManager::class,
        );

        $dispatch($this);
    }

    /**
     * Swallows the master's own handling: this file is about what leaves the master.
     *
     * @param SignalDTO $signal Signal being dispatched
     * @param ?string $originNodeId Node the write happened on, or null when it was this one
     */
    protected function handleDaemonSignal(SignalDTO $signal, ?string $originNodeId = null): void
    {
    }

    protected function createSignalRouter(): SignalRouter
    {
        return Hilos::$sr ?? new SignalRouter();
    }

    protected function createAgentManagerDaemon(): AgentManagerDaemon
    {
        return new RestoreProgressDeliveryTestAgentManagerDaemon();
    }
}

final class RestoreProgressDeliveryTestAgentManagerDaemon extends AgentManagerDaemon
{
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new AgentDaemonCreationFailedException('not used in test');
    }
}

/**
 * A worker server with no links: the dispatch pass refuses to run without one registered.
 */
final class RestoreProgressDeliveryTestWorkerServer extends WorkerServer
{
    public function __construct()
    {
    }

    protected function onStart(): void
    {
    }
}

/**
 * A websocket server holding connections that completed a real handshake instead of owning sockets.
 */
final class RestoreProgressDeliveryTestServer extends WebSocketServer
{
    public function __construct()
    {
    }

    /**
     * Opens one browser connection carrying the given session cookie, through the real handshake.
     *
     * The cookie is what the hash is computed from, on the same line of the same method a live 101
     * computes it on - so a connection here answers the fan-out exactly as a browser's would.
     *
     * @param string $sessionToken Session cookie value this browser arrives with
     * @return WebSocketClientTestProbe The connected probe, for reading deliveries off
     */
    public function connect(string $sessionToken): WebSocketClientTestProbe
    {
        $probe = WebSocketClientTestProbe::createSocketless();
        $probe->feed(
            "GET /ws HTTP/1.1\r\n"
            . "Host: localhost:8092\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Cookie: hilos_session_token=' . $sessionToken . "\r\n"
            . 'Sec-WebSocket-Key: ' . base64_encode('0123456789abcdef') . "\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n",
        );
        $this->addClient($probe);

        return $probe;
    }

    /**
     * Drops the 101 and welcome frame so later application delivery is the only data read from a
     * connection's buffer.
     */
    public function forgetHandshakeBytes(): void
    {
        foreach ($this->clients as $client) {
            if ($client instanceof WebSocketClientTestProbe) {
                $client->flushOutbound();
            }
        }
    }

    /** Materializes due deliveries by draining every socketless client's real delivery queue. */
    public function drainDeliveries(): void
    {
        $deliveryDrain = new ReflectionMethod(WebSocketClient::class, 'drainDelivery');
        foreach ($this->clients as $client) {
            if ($client instanceof WebSocketClientTestProbe) {
                $deliveryDrain->invoke($client, false);
            }
        }
    }

    /**
     * @param resource|Socket $socket Accepted socket
     * @return WebSocketClientInterface Never returned: this server accepts nothing
     * @throws LogicException Always: nothing here listens
     */
    protected function onCreateClient($socket): WebSocketClientInterface
    {
        throw new LogicException('This server accepts no sockets');
    }

    protected function onStart(): void
    {
    }
}
