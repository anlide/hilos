<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Hilos\Auth\Session\SessionCookieName;
use Hilos\Backup\BackupScope;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Socket\Worker\WorkerCircleOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use Closure;
use Generator;

use Hilos\Cluster\ClusterContext;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Cluster\Peer\DTO\PeerFreezePartDTO;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalClientSignalBatch;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModePassSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\FreezeReassessmentDecision;
use Hilos\ProtectedMode\FreezeWindowReassessment;
use Hilos\ProtectedMode\FreezeWindowNotification;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\DTO\ProtectedModeRefreezeSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeVerifySignalData;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeFreezeStore;
use Hilos\ProtectedMode\ProtectedModeAdmissionConstants;
use Hilos\ProtectedMode\ProtectedModeExecutor;
use Hilos\ProtectedMode\ProtectedModeInitiatorRelay;
use Hilos\ProtectedMode\ProtectedModeRefusalCopy;
use Hilos\ProtectedMode\StandaloneProtectedMode;
use Hilos\ProtectedMode\StandaloneWindowAccess;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\RtPreparedDraft;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\BackupRuntime;
use Hilos\Runtime\Stream\RtSyncStreamEncoder;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeWindowRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\Cluster\Peer\NamedPeerTestTransport;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestClient;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestManager;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Socket;
use WeakReference;
use RuntimeException;

/**
 * Unit tests for the single-node freeze.
 *
 * The machine is driven through the request seam an initiator's daemon calls and observed through
 * a recording fake of the local-node port, so entry, refusal and release are pinned without a
 * daemon: entering asks for the roster to stop and tells the initiator to go once it has, a repeat
 * request never re-enters so the stopped-agent roster is not re-rolled - though the initiator of a
 * freeze that already stands is told ready again rather than refused - only the recorded initiator
 * may release, a project that mounts no runtime row never gets a ready, and a switch built over a
 * freeze restored from disk adopts it, so the initiator the row records drives it again.
 */
final class StandaloneProtectedModeTest extends TestCase
{
    private const string INITIATOR_TYPE = 'backup';

    private const int INITIATOR_INDEX = 2;

    private FakeStandaloneExecutor $executor;

    private StandaloneProtectedMode $mode;

    private FakeStandaloneInitiatorRelay $relay;

    protected function setUp(): void
    {
        $this->executor = new FakeStandaloneExecutor();
        $this->mode = new StandaloneProtectedMode($this->executor);
        $this->relay = new FakeStandaloneInitiatorRelay();
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerProtectedModeInitiatorRelay($this->relay);
        $this->mount();
    }

    protected function tearDown(): void
    {
        Hilos::$cluster = null;
        Hilos::$rt = null;

        parent::tearDown();
    }

    #[TestWith(['installed'])]
    #[TestWith(['window ended'])]
    #[TestWith(['replacement window'])]
    #[TestWith(['socket closed'])]
    public function testNativeStandaloneWelcomeWaitsForItsLocalAdmission(string $transition): void
    {
        $this->enterDirectWindowOnTheRuntimeRow();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $token = 'fedcba9876543210fedcba9876543210';
        $code = 'new verifier';
        $session = StateProtectedModeRuntime::hashSessionToken($token);
        $pass = hash(ProtectedModeAdmissionConstants::PASS_HASH_ALGO, $code);
        $tokens = array_map(static fn (int $number): string => sprintf('%032x', $number), range(1, 41));
        $older = array_map(StateProtectedModeRuntime::hashSessionToken(...), $tokens);
        $circleToken = '11111111111111111111111111111111';
        $circle = [...$older, StateProtectedModeRuntime::hashSessionToken($circleToken)];
        $this->withDaemonTruthSource(static function () use ($row, $older, $pass, $circle): void {
            foreach ($older as $hash) {
                $row->actions->issuePass($hash);
                $row->actions->admitSession($hash);
            }
            $row->actions->issuePass($pass);
            $row->actions->admitCircle(new VerifierCircleSnapshot(count($circle), $circle));
        });
        $environment = Hilos::$env;
        $router = Hilos::$sr;
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = new SignalRouter();
        $loop = new EventLoop();
        $workers = $this->circleTestServer();
        $work = $workers->circleWork();
        $work->bind($loop);
        $manager = new DeliveryTestManager();
        $manager->registerServer($workers);
        Hilos::$cluster->registerProtectedMode($this->mode);
        $shared = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($manager);
        $shared->peerDemand = static fn (): bool => true;
        $peerTurns = 0;
        $peerWork = $loop->createReadyWork(static function () use ($shared, $loop, &$peerTurns): void {
            $peer = $shared->peer($loop);
            if ($peer->takeExact(4096) !== null) {
                ++$peerTurns;
            }
        });
        [$client, $wire] = $this->startWindowWelcome($loop, $manager, $token, $code);
        $room = false;
        RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1));
        RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
            return $room;
        });
        try {
            $this->withDaemonTruthSource(static fn () => $row->actions->updateProgressEpoch('pending'));
            $maxSteps = 0;
            $maxBytes = 0;
            for ($turn = 0; $turn < 160; ++$turn) {
                $peerWork->markReady();
                $this->advanceWindowLoop($loop, 1);
                $maxSteps = max($maxSteps, $shared->peer($loop)->usedSteps() + $shared->worker($loop)->usedSteps());
                $maxBytes = max($maxBytes, $shared->peer($loop)->usedBytes() + $shared->worker($loop)->usedBytes());
            }
            $this->assertGreaterThan(32, $peerTurns);
            $this->assertFalse($work->hasWork());
            $this->assertCount(1, new ReflectionProperty($work, 'windowWritesWaitingForRt')->getValue($work));
            $this->assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $maxSteps);
            $this->assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $maxBytes);
            $this->assertFalse($client->handshakeDone());
            $this->assertFalse($row->admits($session));
            $read = [$wire];
            $write = $except = [];
            $this->assertSame(0, socket_select($read, $write, $except, 0));

            if ($transition === 'socket closed') {
                $client->markShouldClose();
                $this->advanceWindowLoop($loop, 2);
            }
            $room = true;
            RtOrdinaryAdmission::handOnCommitted();
            if ($transition === 'window ended' || $transition === 'replacement window') {
                $this->withDaemonTruthSource(static function () use ($row, $transition, $circle): void {
                    $row->actions->enterDeactivating();
                    if ($transition === 'replacement window') {
                        $row->actions->enterInactive();
                        $row->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
                            'restore', self::INITIATOR_TYPE, self::INITIATOR_INDEX, null, null, 'next-window',
                        ), 'next-operator');
                        $row->actions->admitCircle(new VerifierCircleSnapshot(count($circle), $circle));
                    }
                });
            }
            $this->awaitWindowWelcome($loop, $client);
            $this->assertSame($transition === 'installed', $row->admits($session));
            if ($transition === 'socket closed') {
                $this->assertFalse($client->handshakeDone());
                return;
            }

            $this->assertTrue($client->handshakeDone());
            $this->assertSame($session, $client->sessionTokenHash);
            $this->assertSame($transition !== 'installed', $this->readWindowWelcome($client, $wire)['active']);
            if ($transition !== 'installed') {
                return;
            }

            $this->assertSame([...$older, $session], $row->admittedSessionTokenHashes);
            $basis = $row->windowHashValues(passes: false);
            foreach ([[$token, $code], [$tokens[0], null], [$circleToken, null]] as [$returning, $presented]) {
                [$tab, $tabWire] = $this->startWindowWelcome($loop, $manager, $returning, $presented);
                try {
                    $this->awaitWindowWelcome($loop, $tab);
                    $this->assertFalse($this->readWindowWelcome($tab, $tabWire)['active']);
                    $this->assertTrue($basis->reader()->sharesValueWith($row->windowHashValues(passes: false)->reader()));
                } finally {
                    $tab->close();
                    socket_close($tabWire);
                }
            }
        } finally {
            RtOrdinaryAdmission::reset();
            $client->close();
            socket_close($wire);
            $peerWork->close();
            $work->bind(null);
            $loop->close();
            Hilos::$sr = $router;
            Hilos::$env = $environment;
        }
    }

    #[TestWith([false], 'new direct window')]
    #[TestWith([true], 'restored full window with a long initiator identity')]
    public function testLongOperationWaitsForTheFirstPhysicalWelcome(bool $restore): void
    {
        $operation = str_repeat('maintenance/п', 3000);
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $this->withDaemonTruthSource(static function () use ($row, $operation, $restore): void {
            if (!$restore) {
                $row->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
                    $operation, self::INITIATOR_TYPE, self::INITIATOR_INDEX, null, null, 'browser-window',
                ), null);
                return;
            }
            $row->actions->restoreFromDisk(StateProtectedModeRuntime::fromRow([
                StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING,
                StateProtectedModeRuntime::entryMode => StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
                StateProtectedModeRuntime::operation => $operation,
                StateProtectedModeRuntime::freezeId => 'browser-window',
                StateProtectedModeRuntime::initiatorAgentType => self::INITIATOR_TYPE,
                StateProtectedModeRuntime::initiatorAgentIndex => self::INITIATOR_INDEX,
                StateProtectedModeRuntime::initiatorSessionTokenHash => str_repeat('historical-identity/', 2000),
                StateProtectedModeRuntime::passHashes => [],
                StateProtectedModeRuntime::admittedSessionTokenHashes => [],
                StateProtectedModeRuntime::circleSessionTokenHashes => [],
                StateProtectedModeRuntime::circleNamedCount => 0,
                StateProtectedModeRuntime::enteredFromBrowser => true,
            ]));
        });
        Hilos::$cluster->registerProtectedMode($this->mode);
        $environment = Hilos::$env;
        $router = Hilos::$sr;
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = new SignalRouter();
        $loop = new EventLoop();
        $workers = $this->circleTestServer();
        $work = $workers->circleWork();
        $work->bind($loop);
        $manager = new DeliveryTestManager();
        $manager->registerServer($workers);
        $shared = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($manager);
        $shared->peerDemand = static fn (): bool => true;
        $peerTurns = 0;
        $peer = $loop->createReadyWork(static function () use ($shared, $loop, &$peerTurns): void {
            if ($shared->peer($loop)->takeExact(PeerFreezePartDTO::MAX_PART_BYTES) !== null) {
                ++$peerTurns;
            }
        });
        [$client, $wire] = $this->startWindowWelcome($loop, $manager, 'fedcba9876543210fedcba9876543210', null);
        $collector = Hilos::$ac;
        Hilos::$ac = new AnalyticsCollector();
        try {
            $workBytes = 0;
            for ($turn = 0; $turn < 128 && !$client->handshakeDone(); ++$turn) {
                $peer->markReady();
                $this->advanceWindowLoop($loop, 1);
                $peers = $shared->peer($loop);
                $worker = $shared->worker($loop);
                $workBytes += $worker->usedBytes();
                self::assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $peers->usedSteps() + $worker->usedSteps());
                self::assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $peers->usedBytes() + $worker->usedBytes());
                if (!$client->handshakeDone()) {
                    $read = [$wire];
                    $write = $except = [];
                    self::assertSame(0, socket_select($read, $write, $except, 0));
                }
            }

            self::assertGreaterThan(1, $peerTurns);
            self::assertGreaterThan(strlen($operation), $workBytes);
            self::assertTrue($client->handshakeDone());
            $client->write();
            $outbound = '';
            $read = [$wire];
            $write = $except = [];
            while (socket_select($read, $write, $except, 0) === 1) {
                $outbound .= socket_read($wire, PeerFreezePartDTO::MAX_PART_BYTES);
                $read = [$wire];
            }
            self::assertStringStartsWith('HTTP/1.1 101', $outbound);
            [, $frame] = explode("\r\n\r\n", $outbound, 2);
            self::assertSame(126, ord($frame[1]));
            $welcome = json_decode(substr($frame, 4), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(SignalTypeConstants::HANDSHAKE, $welcome['type']);
            self::assertSame($operation, $welcome['data']['protectedMode']['operation']);
            self::assertTrue($welcome['data']['protectedMode']['active']);
            self::assertTrue($welcome['data']['analyticsEnabled']);
            $notice = $this->mode->captureWindowLockoutRule();
            self::assertInstanceOf(Closure::class, $notice);
            self::assertTrue($notice($client->acceptKey, $client->sessionTokenHash));
        } finally {
            $client->close();
            socket_close($wire);
            $peer->close();
            $work->bind(null);
            $loop->close();
            Hilos::$sr = $router;
            Hilos::$env = $environment;
            Hilos::$ac = $collector;
        }
    }

    public function testWelcomeFrameAssemblyPaysForTheFinalSliceAndAppendSeparately(): void
    {
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        try {
            $operation = str_repeat('maintenance/', 800);
            $view = Hilos::$rt->hilosProtectedModeRuntime;
            $this->withDaemonTruthSource(static fn () => $view->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
                $operation, self::INITIATOR_TYPE, self::INITIATOR_INDEX, null, null, 'browser-window',
            ), null));
            $client = WebSocketClientTestProbe::createSocketless();
            $prepare = new ReflectionMethod(WebSocketClient::class, 'prepareProtectedModeUpgrade');
            $http = "HTTP/1.1 101 Switching Protocols\r\n\r\n";
            $start = static fn (): Generator => $prepare->invoke(
                $client, $http, SessionCookieName::resolve(), true, $view->phase, false, $view->operationValue(),
            );
            $reference = $start();
            $steps = iterator_to_array($reference, preserve_keys: false);
            $bytes = $reference->getReturn();
            $json = substr($bytes, strlen($http) + 4);
            $last = strlen($json) % PeerFreezePartDTO::MAX_PART_BYTES ?: PeerFreezePartDTO::MAX_PART_BYTES;
            self::assertSame($operation, json_decode($json, true, flags: JSON_THROW_ON_ERROR)['data']['protectedMode']['operation']);
            self::assertSame([$last, $last], array_slice($steps, -2));

            $split = $start();
            for ($step = 0, $limit = count($steps) - 2; $step < $limit; ++$step) {
                $split->current();
                $split->next();
            }
            $allowance = new RtWorkBudget(2, $last);
            self::assertSame($last, $allowance->takeExact($split->current()));
            $split->next();
            self::assertTrue($split->valid());
            self::assertNull($allowance->takeExact($split->current()));
            $allowance = new RtWorkBudget(1, $last);
            self::assertSame($last, $allowance->takeExact($split->current()));
            $split->next();
            self::assertSame($bytes, $split->getReturn());
        } finally {
            Hilos::$env = $environment;
        }
    }

    public function testPreparedWelcomeSharesTheExistingOutboundCapacity(): void
    {
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $this->withDaemonTruthSource(static fn () => $row->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
            'maintenance', self::INITIATOR_TYPE, self::INITIATOR_INDEX, null, null, 'browser-window',
        ), null));
        Hilos::$cluster->registerProtectedMode($this->mode);
        $environment = Hilos::$env;
        $router = Hilos::$sr;
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = new SignalRouter();
        $loop = new EventLoop();
        $workers = $this->circleTestServer();
        $work = $workers->circleWork();
        $work->bind($loop);
        $manager = new DeliveryTestManager();
        $manager->registerServer($workers);
        $token = 'fedcba9876543210fedcba9876543210';
        $cap = new ReflectionProperty(AbstractClient::class, 'maxWriteBufferBytes');
        $occupied = new ReflectionProperty(WebSocketClient::class, 'afterPackingBytes');
        try {
            [$reference, $wire] = $this->startWindowWelcome($loop, $manager, $token, null);
            try {
                $this->awaitWindowWelcome($loop, $reference);
                self::assertTrue($reference->handshakeDone());
                $response = socket_read($wire, PeerFreezePartDTO::MAX_PART_BYTES);
                self::assertStringStartsWith('HTTP/1.1 101', $response);
                self::assertStringContainsString('Set-Cookie: ' . SessionCookieName::resolve() . '=' . $token, $response);
            } finally {
                $reference->close();
                socket_close($wire);
            }

            $alreadyHeld = 23;
            foreach ([0, 1] as $shortfall) {
                [$client, $wire] = $this->startWindowWelcome($loop, $manager, $token, null);
                try {
                    $cap->setValue($client, strlen($response) + $alreadyHeld - $shortfall);
                    $occupied->setValue($client, $alreadyHeld);
                    $before = Hilos::$sr->getQueuedSignalCount();
                    $this->awaitWindowWelcome($loop, $client);
                    if ($shortfall === 0) {
                        self::assertTrue($client->handshakeDone());
                        self::assertSame($response, socket_read($wire, PeerFreezePartDTO::MAX_PART_BYTES));
                        self::assertSame($before + 1, Hilos::$sr->getQueuedSignalCount());
                    } else {
                        self::assertTrue($client->shouldClose());
                        self::assertFalse($client->handshakeDone());
                        self::assertSame('', $client->capturedAcceptKey);
                        self::assertSame('', $client->outboundBytes());
                        self::assertSame($before, Hilos::$sr->getQueuedSignalCount());
                    }
                } finally {
                    $client->close();
                    socket_close($wire);
                }
            }
        } finally {
            $work->bind(null);
            $loop->close();
            Hilos::$sr = $router;
            Hilos::$env = $environment;
        }
    }

    /** @return array{WebSocketClientTestProbe, Socket} Original HTTP upgrade and its wire */
    private function startWindowWelcome(EventLoop $loop, DeliveryTestManager $manager, string $token, ?string $code): array
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        [$socket, $wire] = $sockets;
        socket_set_nonblock($socket);
        socket_set_nonblock($wire);
        $client = new WebSocketClientTestProbe($socket);
        $client->setProtectedModeAdmissionRecorder($manager);
        $client->attachEventLoop($loop, static function () use ($client): void {
            $client->read();
            $client->write();
        });
        $path = '/ws';
        if ($code !== null) {
            $path .= '?' . ProtectedModeAdmissionConstants::HILOS_PASS_QUERY_PARAM . '=' . rawurlencode($code);
        }
        $cookie = SessionCookieName::resolve() . '=' . $token;
        $request = "GET {$path} HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Cookie: {$cookie}\r\nSec-WebSocket-Key: " . base64_encode('0123456789abcdef') . "\r\nSec-WebSocket-Version: 13\r\n\r\n";
        $this->assertSame(strlen($request), socket_write($wire, $request));

        return [$client, $wire];
    }

    private function awaitWindowWelcome(EventLoop $loop, WebSocketClientTestProbe $client): void
    {
        for ($turn = 0; $turn < 256 && !$client->handshakeDone() && !$client->shouldClose(); ++$turn) {
            $this->advanceWindowLoop($loop, 1);
        }
    }

    /** @return array<string, mixed> Protected-mode state in the first physical WebSocket frame */
    private function readWindowWelcome(WebSocketClientTestProbe $client, Socket $wire): array
    {
        $this->assertTrue($client->handshakeDone());
        $client->write();
        $outbound = socket_read($wire, 4096);
        $this->assertStringStartsWith('HTTP/1.1 101', $outbound);
        [, $frame] = explode("\r\n\r\n", $outbound, 2);
        $header = ord($frame[1]) === 126 ? 4 : 2;
        $welcome = json_decode(substr($frame, $header), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(SignalTypeConstants::HANDSHAKE, $welcome['type']);

        return $welcome['data']['protectedMode'];
    }

    #[TestWith([false], 'release')]
    #[TestWith([true], 'revoke')]
    #[TestWith([false, true], 'long configured copy')]
    #[TestWith([false, false, true], 'long operation in both notices')]
    public function testNativeWindowNoticesAndWorkerVisitsShareTheFreezeAllowance(
        bool $revoke, bool $longFrame = false, bool $longOperation = false,
    ): void {
        $operation = $longOperation ? str_repeat('maintenance/п', 2450) : 'restore';
        $this->enterDirectWindowOnTheRuntimeRow($operation);
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $session = StateProtectedModeRuntime::hashSessionToken('browser session');
        $environment = Hilos::$env;
        $router = Hilos::$sr;
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = new SignalRouter();
        $loop = new EventLoop();
        $workers = $this->circleTestServer();
        $browsers = new WindowNoticeTestServer();
        $manager = new DeliveryTestManager();
        $manager->registerServer($workers);
        $manager->registerServer($browsers);
        new ReflectionProperty(DaemonManager::class, 'eventLoop')->setValue($manager, $loop);
        Hilos::$cluster->registerProtectedMode($this->mode);
        Hilos::$cluster->registerProtectedModeClientNotifier($manager);
        $budget = new ReflectionProperty(DaemonManager::class, 'freezeDispatchBudget')->getValue($manager);
        $work = $workers->circleWork();
        $work->bind($loop);
        [$worker, $ipc] = $this->openWindowIpc($workers);
        new ReflectionMethod(AbstractServer::class, 'addClient')->invoke($workers, $worker);
        $dispatch = new ReflectionMethod(DaemonManager::class, 'dispatchSignals');
        $tabs = [];
        $executor = new DaemonProtectedModeExecutor(circleWork: $work);
        try {
            foreach (range(1, 21) as $_) {
                $tabs[] = $this->openWindowTab($browsers, $session);
            }
            $otherSessions = array_map(StateProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 41)));
            $this->withDaemonTruthSource(static function () use ($row, $otherSessions): void {
                foreach ($otherSessions as $hash) {
                    $row->actions->admitSession($hash);
                }
                $row->actions->admitCircle(new VerifierCircleSnapshot(count($otherSessions), $otherSessions));
                $row->actions->issuePass('first code');
            });
            $message = $longFrame ? str_repeat('Verification window / résumé. ', 180) : null;
            if ($message === null) {
                $executor->announcePassIssued();
            } else {
                $manager->notifyProtectedModeLockedOutState(new ProtectedModeStateSignalData(
                    active: true, operation: $row->operation, message: $message, acceptsPass: true, passIssued: true,
                ));
            }
            $this->withDaemonTruthSource(static fn () => $row->actions->admitSession($session));
            $generation = $row->freezeId;
            $executor->finishVerifying(new FreezeWindowNotification(
                static fn (): bool => $row->phase === StateProtectedModeRuntime::PHASE_VERIFYING && $row->freezeId === $generation,
                $session,
            ));
            // Another freeze cursor finishes the current dispatch allowance before this browser FIFO runs.
            $competingSteps = 0;
            $work->enqueue((static function () use (&$competingSteps): Generator {
                for ($step = 0; $step < FreezeDispatchBudget::STEPS; ++$step) {
                    yield 1;
                    ++$competingSteps;
                }
            })());
            $loop->tick();
            for ($round = 0; $round < 4; ++$round) {
                $dispatch->invoke($manager);
            }
            $this->assertSame(FreezeDispatchBudget::STEPS, $competingSteps);
            $this->assertSame(0, $manager->encodes);
            $this->assertSame([], $browsers->visited);
            foreach ($tabs as [$tab]) {
                $this->assertSame([], $tab->prepared);
            }
            $this->assertFalse($worker->hasPendingWrite());
            $worker->rtSyncStream()->send(new RtSyncCreatedSignalData('notes', 'before-the-window', ['text' => 'earlier RT']));

            // A closed slot stays in the original cursor but cannot take either frame.
            [$closed] = $tabs[0];
            $browsers->dropClient($closed);
            [$replacement, $replacementWire] = $this->openWindowTab($browsers, $session);
            $tabs[] = [$replacement, $replacementWire];
            $maxSteps = 0;
            $maxBytes = 0;
            $paidPayloadBytes = 0;
            for ($turn = 0; $turn < 128; ++$turn) {
                $loop->tick();
                $dispatch->invoke($manager);
                while ($worker->rtSyncStream()->pump(new RtWorkBudget())) {
                }
                $share = $budget->worker($loop);
                $maxSteps = max($maxSteps, $share->usedSteps());
                $maxBytes = max($maxBytes, $share->usedBytes());
                $paidPayloadBytes += $share->usedBytes();
                if (!$work->hasWork() && !$loop->hasReadyWork()
                    && !(new ReflectionMethod(DaemonManager::class, 'hasRunnableSignalDispatch'))->invoke($manager)) {
                    break;
                }
            }
            $this->assertLessThan(128, $turn);
            $this->assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $maxSteps);
            $this->assertGreaterThan(0, $maxBytes);
            $this->assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $maxBytes);
            $this->assertSame([], $closed->prepared);
            $this->assertSame([], $replacement->prepared);
            $expected = [];
            foreach (array_slice($tabs, 1, -1) as [$tab]) {
                $this->assertCount(2, $tab->prepared);
                $first = json_decode($tab->prepared[0]->json, true, flags: JSON_THROW_ON_ERROR);
                $second = json_decode($tab->prepared[1]->json, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(SignalTypeConstants::PROTECTED_MODE, $first['type']);
                $this->assertSame(SignalTypeConstants::PROTECTED_MODE, $second['type']);
                $this->assertTrue($first['data']['active']);
                $this->assertTrue($first['data']['passIssued']);
                if ($longFrame) {
                    $this->assertSame($message, $first['data']['message']);
                }
                $this->assertFalse($second['data']['active']);
                self::assertSame($operation, $first['data']['operation']);
                self::assertSame($operation, $second['data']['operation']);
                $expected[] = $tab->acceptKey;
            }
            $this->assertSame($longOperation ? 0 : ($longFrame ? 1 : 2), $manager->encodes);
            $this->assertSame([...$expected, ...$expected], $browsers->visited);
            $postedBytes = 0;
            foreach (array_slice($tabs, 1, -1) as [$tab]) {
                foreach ($tab->prepared as $frame) {
                    $postedBytes += strlen($frame->json);
                }
            }
            $this->assertGreaterThan($postedBytes, $paidPayloadBytes);
            $read = [$ipc];
            $write = $except = [];
            $this->assertSame(0, socket_select($read, $write, $except, 0));
            $this->assertTrue($worker->hasPendingWrite());
            $worker->write();
            $rtPrefix = trim(socket_read($ipc, 4096));
            $this->assertInstanceOf(WorkerRtSyncStreamDTO::class, WorkerDTO::factoryWorkerDTO($rtPrefix));
            $this->assertTrue($worker->hasPendingWrite());
            if ($revoke) {
                $this->withDaemonTruthSource(static function () use ($row): void {
                    $row->actions->enterDeactivating();
                    $row->actions->enterInactive();
                    $row->actions->enterVerificationWindow(new ProtectedModeQuiesceData(
                        'restore', self::INITIATOR_TYPE, self::INITIATOR_INDEX, null, null, 'next-window',
                    ), 'next-operator');
                });
            }
            $worker->writeLimit = 8;
            $loop->tick();
            $worker->write();
            $read = [$ipc];
            $write = $except = [];
            $bytes = '';
            if (socket_select($read, $write, $except, 0) === 1) {
                $bytes = socket_read($ipc, 4096);
            }
            if ($revoke) {
                $this->assertSame('', $bytes);
            } else {
                $this->assertSame(substr(WorkerDaemonClient::encodeLine(
                    new WorkerPageAccessReassessConnectionsMessageDTO([$expected[0]]),
                ), 0, $worker->writeLimit), $bytes);
            }
            $worker->writeLimit = null;
            for ($turn = 0; $turn < 128 && $worker->hasPendingWrite(); ++$turn) {
                $loop->tick();
                $worker->write();
                $read = [$ipc];
                $write = $except = [];
                if (socket_select($read, $write, $except, 0) === 1) {
                    $bytes .= socket_read($ipc, 4096);
                }
            }
            $this->assertFalse($worker->hasPendingWrite());
            if ($revoke) {
                $this->assertSame('', $bytes);
            } else {
                $this->assertStringStartsWith(WorkerDaemonClient::encodeLine(
                    new WorkerPageAccessReassessConnectionsMessageDTO([$expected[0]]),
                ), $bytes);
                $keys = [];
                foreach (explode("\n", trim($bytes)) as $line) {
                    $frame = WorkerDTO::factoryWorkerDTO($line);
                    $this->assertInstanceOf(WorkerPageAccessReassessConnectionsMessageDTO::class, $frame);
                    array_push($keys, ...$frame->acceptKeys);
                }
                $this->assertSame($expected, $keys);
            }
        } finally {
            foreach ($tabs as [$tab, $wire]) {
                $tab->close();
                socket_close($wire);
            }
            $worker->close();
            socket_close($ipc);
            $work->bind(null);
            $loop->close();
            Hilos::$sr = $router;
            Hilos::$env = $environment;
        }
    }

    /** @return array{DeliveryTestClient, Socket} Real browser queue and its unread socket */
    private function openWindowTab(WindowNoticeTestServer $server, string $session): array
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        $tab = new DeliveryTestClient($sockets[0]);
        new ReflectionProperty(WebSocketClient::class, 'sessionTokenHashValue')->setValue($tab, $session);
        $server->attach($tab);
        return [$tab, $sockets[1]];
    }

    #[TestWith([DeliveryOutcome::Done], 'publish')]
    #[TestWith([DeliveryOutcome::Expired], 'expire')]
    #[TestWith([DeliveryOutcome::NotDelivered], 'worker exits with buffered input')]
    public function testNativePassAppendKeepsItsOutcomeBehindTheFullRtFifo(DeliveryOutcome $outcome): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $older = $outcome === DeliveryOutcome::NotDelivered
            ? [] : array_map(StateProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 41)));
        $this->withDaemonTruthSource(static function () use ($row, $older): void {
            foreach ($older as $hash) {
                $row->actions->issuePass($hash);
            }
        });
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        $server = $this->circleTestServer();
        $work = $server->circleWork();
        $work->bind($loop);
        [$worker, $wire] = $this->openWindowIpc($server);
        $worker->attachEventLoop($loop, static function (): void {});
        $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
        RtOrdinaryAdmission::bindSourceQueue($queue);
        $room = false;
        RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
            return $room;
        });
        try {
            $this->withDaemonTruthSource(static fn () => $row->actions->updateProgressEpoch('pending'));
            $new = StateProtectedModeRuntime::hashSessionToken('fresh code');
            $pass = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, $new, $row->freezeId);
            $worker->windowNow = $pass->deadlineAtMs - 1;
            $request = WorkerProtectedModeWindowRequestDTO::forSignal($pass, 1);
            $this->readWorkerLines($worker, $wire, $request);
            $this->advanceWindowLoop($loop, 256);
            $this->assertCount(1, new ReflectionProperty($work, 'windowWritesWaitingForRt')->getValue($work));
            $this->assertFalse($work->hasWork());
            $this->assertFalse($worker->hasPendingWrite());
            $this->assertSame($older, $row->passHashes);

            if ($outcome === DeliveryOutcome::Expired) {
                $worker->windowNow = $pass->deadlineAtMs;
            } elseif ($outcome === DeliveryOutcome::NotDelivered) {
                $budget = $work->transportBudget();
                $this->assertTrue($work->reserveTransport(FreezeDispatchBudget::BYTES - $budget->usedBytes()));
                $tail = WorkerDaemonClient::encodeLine(new WorkerPongDTO());
                $this->assertSame(strlen($tail), socket_write($wire, $tail));
                $this->assertTrue(socket_shutdown($wire, 1));
                $worker->read();
                $this->assertTrue(new ReflectionProperty(AbstractClient::class, 'readEnded')->getValue($worker));
                $this->assertFalse($worker->shouldClose());
            }
            $room = true;
            RtOrdinaryAdmission::handOnCommitted();
            $this->advanceWindowLoop($loop, 32);
            $this->assertSame($outcome === DeliveryOutcome::Done ? [...$older, $new] : $older, $row->passHashes);
            $this->assertNotContains('announcePassIssued', $this->executor->calls);
            if ($outcome === DeliveryOutcome::NotDelivered) {
                $this->assertSame(0, $queue->pendingOperations());
                $this->assertFalse($worker->shouldClose());
                $worker->read();
                $this->assertTrue($worker->shouldClose());
                $worker->close();
                $this->assertSame('', socket_read($wire, 4096, PHP_BINARY_READ));
                return;
            }
            $expected = new ProtectedModeWindowOutcomeDTO(1, $outcome);
            $loop->tick();
            $worker->write();
            $this->assertSame(WorkerDaemonClient::encodeLine($expected), socket_read($wire, 4096));
            $this->assertFalse($worker->hasPendingWrite());
        } finally {
            RtOrdinaryAdmission::reset();
            $worker->close();
            socket_close($wire);
            $work->bind(null);
            $loop->close();
            Hilos::$env = $environment;
        }
    }

    #[TestWith([false, false], 'unchanged window')]
    #[TestWith([true, false], 'next direct window')]
    #[TestWith([true, true], 'full refreeze')]
    #[TestWith([true, false, true], 'expiry behind RT before the next direct window')]
    #[TestWith([true, true, true], 'expiry behind RT before full refreeze')]
    public function testNativePassKeepsTheWindowTakenAtIngress(bool $replace, bool $full, bool $behindRt = false): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        if ($full) {
            $this->mode->requestEnable($this->enableData());
            $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
            $this->enterVerifyingOnTheRuntimeRow();
        } else {
            $this->enterDirectWindowOnTheRuntimeRow();
        }
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        $server = $this->circleTestServer();
        $work = $server->circleWork();
        $work->bind($loop);
        $settle = null;
        $agents = $this->createStub(AgentManagerDaemon::class);
        $agents->method('handleWorkerRtSyncStream')->willReturnCallback(
            static function (RtSyncStreamOperation $operation, Closure $completion) use (&$settle): void {
                $settle = $completion;
            },
        );
        [$worker, $wire] = $this->openWindowIpc($server, $agents);
        $worker->attachEventLoop($loop, static function () use ($behindRt, $worker): void {
            if ($behindRt) {
                $worker->read();
                $worker->write();
            }
        });
        try {
            $hash = StateProtectedModeRuntime::hashSessionToken('first code');
            $pass = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, $hash);
            $this->assertNull($pass->freezeId);
            $worker->windowNow = $pass->deadlineAtMs - 1;
            $originalWindow = null;
            if ($behindRt) {
                $worker->setRtSyncStreamWake(static function (): void {});
                $operation = RtSyncStreamOperation::fromSignalData(
                    new RtSyncCreatedSignalData('notes', 'a-note', ['text' => 'an ordinary RT write']), 1,
                );
                $stream = new RtSyncStreamEncoder($operation);
                $part = RtSyncStreamFrame::part(str_repeat('b', 32), 1, 0, true, $stream->nextPart(new RtWorkBudget()));
                $this->readWorkerLines($worker, $wire, new WorkerRtSyncStreamDTO($part));
            }
            $this->readWorkerLines($worker, $wire, WorkerProtectedModeWindowRequestDTO::forSignal($pass, 1));
            if ($behindRt) {
                $held = new ReflectionProperty(WorkerClient::class, 'nativeRtHold')->getValue($worker);
                $this->assertCount(1, $held);
                $originalWindow = $held->bottom()[2];
                $this->assertInstanceOf(StandaloneWindowAccess::class, $originalWindow);
                $this->assertFalse($work->hasWork());
                $worker->windowNow = $pass->deadlineAtMs;
            } else {
                $this->assertTrue($work->hasWork());
            }
            $this->assertFalse($worker->hasPendingWrite());
            $this->assertSame([], $row->passHashes);

            if ($replace && $full) {
                $this->mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
                $this->withDaemonTruthSource(function () use ($row): void {
                    $row->actions->enterActivating($this->executor->freeze, $this->executor->activatingAcceptKey);
                    $this->mode->onRosterStopped();
                    $row->actions->enterActive();
                });
                $this->mode->requestVerify(new ProtectedModeVerifySignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
                $this->enterVerifyingOnTheRuntimeRow();
            } elseif ($replace) {
                $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
                $this->withDaemonTruthSource($row->actions->enterInactive(...));
                $this->enterDirectWindowOnTheRuntimeRow();
            }
            $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
            $this->assertNull($row->freezeId);
            if ($behindRt) {
                $this->assertNotSame($originalWindow, $this->mode->captureWindowPass($pass, $work));
                for ($turn = 0; $turn < FreezeDispatchBudget::STEPS && $settle === null; ++$turn) {
                    $worker->rtSyncStream()->pump(new RtWorkBudget());
                }
                $this->assertInstanceOf(Closure::class, $settle);
                $settle(true);
                $released = new ReflectionProperty(WorkerClient::class, 'nativeRtReleases')->getValue($worker);
                $this->assertSame($originalWindow, $released->top()->bottom()[2]);
            }
            $this->advanceWindowLoop($loop);
            $this->assertSame($replace ? [] : [$hash], $row->passHashes);
            $this->assertSame($replace ? 0 : 1, count(array_keys($this->executor->calls, 'announcePassIssued', true)));
            $expected = match (true) {
                $behindRt => new ProtectedModeWindowOutcomeDTO(1, DeliveryOutcome::Expired),
                $replace => new ProtectedModeWindowOutcomeDTO(1, DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::HandlerFailed)),
                default => new ProtectedModeWindowOutcomeDTO(1, DeliveryOutcome::Done),
            };
            $loop->tick();
            $worker->write();
            $written = socket_read($wire, 4096);
            $this->assertIsString($written);
            if ($behindRt) {
                [$ackLine, $written] = explode("\n", $written, 2);
                $ack = WorkerDTO::factoryWorkerDTO($ackLine);
                $this->assertInstanceOf(WorkerRtSyncStreamDTO::class, $ack);
                $this->assertTrue($ack->frame->isAnswer());
            }
            $this->assertSame(WorkerDaemonClient::encodeLine($expected), $written);
            $this->assertFalse($worker->hasPendingWrite());
        } finally {
            $worker->close();
            $work->bind(null);
            $loop->close();
            socket_close($wire);
            Hilos::$env = $environment;
        }
    }

    public function testWindowRequestUsesTheMasterIngressAndCompletesOnce(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $client = new ReflectionClass(WorkerClient::class)->newInstanceWithoutConstructor();
        $request = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-a');
        $frame = WorkerProtectedModeWindowRequestDTO::forSignal($request, 1);
        $receive = new ReflectionMethod(WorkerClient::class, 'processMessage');
        $this->withDaemonTruthSource(function () use ($client, $receive, $frame): void {
            $receive->invoke($client, $frame->toJson());
            $receive->invoke($client, $frame->toJson());
        });

        $this->assertSame(['hash-a'], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
        $outcome = $this->readWindowOutcome($client);
        $this->assertSame(1, $outcome->requestId);
        $this->assertSame(DeliveryOutcome::Done, $outcome->outcome);
    }

    public function testWindowRequestWithoutAnActiveFreezeIsRefused(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $client = new ReflectionClass(WorkerClient::class)->newInstanceWithoutConstructor();
        $request = new ProtectedModeProgressSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $frame = WorkerProtectedModeWindowRequestDTO::forSignal($request, 1);
        new ReflectionMethod(WorkerClient::class, 'processMessage')->invoke($client, $frame->toJson());

        $outcome = $this->readWindowOutcome($client);
        $this->assertSame(1, $outcome->requestId);
        $this->assertSame(DeliveryOutcome::Refused, $outcome->outcome);
        $this->assertSame(DeliveryRefusalReason::HandlerFailed, $outcome->refusal?->reason);
        $this->assertNull(Hilos::$rt->hilosProtectedModeRuntime->progressAt);
    }

    public function testAWindowRequestChecksItsOriginalDeadlineWhenReleasedFromRt(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $client = new ReflectionClass(WorkerClient::class)->newInstanceWithoutConstructor();
        $client->setRtSyncStreamWake(static function (): void {});
        $receive = new ReflectionMethod(WorkerClient::class, 'processMessage');
        $stream = new WorkerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('a', 32), 1));
        $receive->invoke($client, $stream->toJson());
        $this->assertTrue($client->rtSyncStream()->isReading());

        $request = new ProtectedModePassSignalData(
            self::INITIATOR_TYPE,
            self::INITIATOR_INDEX,
            'hash-a',
            deadlineAtMs: TimeHelper::nowMs() - 1,
        );
        $frame = WorkerProtectedModeWindowRequestDTO::forSignal($request, 1);
        $receive->invoke($client, $frame->toJson());
        $this->assertSame($frame->toJson() . "\n", new ReflectionProperty(WorkerClient::class, 'heldForRtSyncStream')->getValue($client));

        $client->rtSyncStream()->pump(new RtWorkBudget());
        new ReflectionMethod(WorkerClient::class, 'processReadBuffer')->invoke($client);

        $this->assertSame([], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
        $outcome = $this->readWindowOutcome($client);
        $this->assertSame(1, $outcome->requestId);
        $this->assertSame(DeliveryOutcome::Expired, $outcome->outcome);
    }

    #[DataProvider('circleRtOutcomes')]
    public function testACircleWaitsForRtAndSettlesOnceWithoutFurtherInput(DeliveryOutcome $expected, bool $beforeLast = false): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $server = new class extends WorkerServer {
            public function __construct()
            {
            }

            protected function onStart(): void
            {
            }
        };
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        [$client, $peer] = $this->openWindowIpc($server);
        [$other, $otherPeer] = $this->openWindowIpc($server);
        try {
            $client->attachEventLoop($loop, static function (): void {});
            $client->setRtSyncStreamWake(static function (): void {});
            $work = $server->circleWork();
            $stream = new WorkerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('b', 32), 1));
            $this->readWorkerLines($client, $peer, $stream);
            $this->assertTrue($client->rtSyncStream()->isReading());

            $hashes = array_map(StateProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 150)));
            $data = new ProtectedModeCircleSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 1, $hashes, $row->freezeId);
            $output = new WorkerCircleOutput(1, $data);
            $client->windowNow = $data->deadlineAtMs - 1;
            $last = null;
            while (!$output->isFinished()) {
                $part = $output->advance(new RtWorkBudget());
                if ($part === null) {
                    continue;
                }
                $this->readWorkerLines($client, $peer, $part);
                while ($work->hasWork()) {
                    $this->withDaemonTruthSource(static fn () => $work->advance(new RtWorkBudget(12, 16384)));
                }
                $this->assertSame([], $row->circleSessionTokenHashes);
                if ($part->part === 0) {
                    $pass = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'a-pass');
                    $this->readWorkerLines($other, $otherPeer, WorkerProtectedModeWindowRequestDTO::forSignal($pass, 1));
                    $this->assertSame(DeliveryOutcome::Done, $this->readWindowOutcome($other)->outcome);
                    $this->assertSame(['a-pass'], $row->passHashes);
                    $this->readWorkerLines($client, $peer, $part); // Same transport position delivered twice.
                    $work->advance(new RtWorkBudget(12, 16384));
                }
                $last = $part;
                if ($beforeLast) {
                    break;
                }
            }
            $held = new ReflectionProperty(WorkerClient::class, 'heldForRtSyncStream')->getValue($client);
            if ($beforeLast) {
                $this->assertFalse($last->last);
                $this->assertSame('', $held);
            } else {
                $this->assertStringContainsString($last->toJson(), $held);
            }
            $this->assertNotContains('finishVerifying', $this->executor->calls);
            if ($expected === DeliveryOutcome::Expired) {
                $client->windowNow = $data->deadlineAtMs;
                $assembly = new ReflectionProperty(WorkerClient::class, 'circleInputs')->getValue($client)[1];
                $assembly->timer->armAt(0.0);
                $loop->tick();
                $work->advance(new RtWorkBudget(12, 16384));
                $this->assertSame($expected, $this->readWindowOutcome($client)->outcome);
            }
            $client->rtSyncStream()->pump(new RtWorkBudget());
            $client->read();
            if ($beforeLast) {
                do {
                    $last = $output->advance(new RtWorkBudget());
                } while ($last === null);
            }
            while ($work->hasWork()) {
                $this->withDaemonTruthSource(static fn () => $work->advance(new RtWorkBudget(12, 16384)));
            }
            $this->readWorkerLines($client, $peer, $last);
            while ($work->hasWork()) {
                $this->withDaemonTruthSource(static fn () => $work->advance(new RtWorkBudget(12, 16384)));
            }

            $this->assertSame($expected, $this->readWindowOutcome($client)->outcome);
            $applied = $expected === DeliveryOutcome::Done;
            $this->assertSame($applied ? $hashes : [], $row->circleSessionTokenHashes);
            $this->assertSame($applied ? 1 : 0, count(array_keys($this->executor->calls, 'finishVerifying', true)));
        } finally {
            $client->close();
            $other->close();
            $loop->close();
            socket_close($peer);
            socket_close($otherPeer);
            Hilos::$env = $environment;
        }
    }

    /** @return iterable<string, array{DeliveryOutcome, bool}> Outcomes controlled at the original deadline */
    public static function circleRtOutcomes(): iterable
    {
        yield 'applies after RT' => [DeliveryOutcome::Done, false];
        yield 'expires without an RT release' => [DeliveryOutcome::Expired, false];
        yield 'expires without another part' => [DeliveryOutcome::Expired, true];
    }

    public function testRtReleaseDoesNotTurnAnExtractedFirstPartIntoAReplay(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $settle = null;
        $agents = $this->createMock(AgentManagerDaemon::class);
        $agents->expects($this->once())->method('handleWorkerRtSyncStream')->willReturnCallback(
            static function (RtSyncStreamOperation $operation, Closure $completion) use (&$settle): void {
                $settle = $completion;
            },
        );
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $server = $this->circleTestServer();
        [$client, $peer] = $this->openWindowIpc($server, $agents);
        try {
            $client->setRtSyncStreamWake(static function (): void {});
            $operation = RtSyncStreamOperation::fromSignalData(
                new RtSyncCreatedSignalData('notes', 'a-note', ['text' => 'an ordinary RT write']), 1,
            );
            $stream = new RtSyncStreamEncoder($operation);
            $streamFrame = new WorkerRtSyncStreamDTO(
                RtSyncStreamFrame::part(str_repeat('b', 32), 1, 0, true, $stream->nextPart(new RtWorkBudget())),
            );
            $hash = StateProtectedModeRuntime::hashSessionToken('a-verifier-session');
            $data = new ProtectedModeCircleSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 1, [$hash], $row->freezeId);
            // One deadline for both requests: the clock below stands a millisecond short of it.
            $progress = WorkerProtectedModeWindowRequestDTO::forSignal(
                new ProtectedModeProgressSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, deadlineAtMs: $data->deadlineAtMs), 1,
            );
            $client->windowNow = $data->deadlineAtMs - 1;
            $work = $server->circleWork();
            $output = new WorkerCircleOutput(2, $data);
            $part = $output->advance(new RtWorkBudget());
            $this->assertTrue($part->last);
            $this->readWorkerLines($client, $peer, $streamFrame, $progress, $part);
            $this->assertTrue($work->hasWork());
            $this->assertSame([], $this->windowOutcomes($client));

            for ($turn = 0; $turn < 32 && $settle === null; ++$turn) {
                $client->rtSyncStream()->pump(new RtWorkBudget());
            }
            $this->assertInstanceOf(Closure::class, $settle);
            $settle(true);
            $replayedBytes = new ReflectionProperty(WorkerClient::class, 'replayedBytes');
            $this->assertSame(strlen(WorkerDaemonClient::encodeLine($progress)), $replayedBytes->getValue($client));

            for ($turn = 0; $turn < 128; ++$turn) {
                $this->withDaemonTruthSource(static fn () => $work->advance(new RtWorkBudget(32, 32768)));
                $this->withDaemonTruthSource($client->read(...));
                $this->assertGreaterThanOrEqual(0, $replayedBytes->getValue($client));
                if (!$work->hasWork() && $replayedBytes->getValue($client) === 0) {
                    break;
                }
            }
            $this->readWorkerLines($client, $peer, $part);
            $work->advance(new RtWorkBudget());
            $this->assertSame([1, 2], array_map(static fn ($outcome) => $outcome->requestId, $this->windowOutcomes($client)));
            $this->assertSame([DeliveryOutcome::Done, DeliveryOutcome::Done], array_map(
                static fn ($outcome) => $outcome->outcome, $this->windowOutcomes($client),
            ));
            $this->assertSame(0, $replayedBytes->getValue($client));
            $this->assertSame([$hash], $row->circleSessionTokenHashes);
        } finally {
            $client->close();
            socket_close($peer);
            Hilos::$env = $environment;
        }
    }

    public function testTheLastPartReadWithEofDoesNotInstallThePhotograph(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $server = $this->circleTestServer();
        [$client, $peer] = $this->openWindowIpc($server);
        try {
            $hashes = array_map(StateProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 100)));
            $data = new ProtectedModeCircleSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 1, $hashes, $row->freezeId);
            $output = new WorkerCircleOutput(1, $data);
            $client->windowNow = $data->deadlineAtMs - 1;
            $work = $server->circleWork();
            $last = null;
            while (!$output->isFinished()) {
                $part = $output->advance(new RtWorkBudget());
                if ($part === null) {
                    continue;
                }
                if ($part->last) {
                    $last = WorkerDaemonClient::encodeLine($part);
                    break;
                }
                $this->readWorkerLines($client, $peer, $part);
                while ($work->hasWork()) {
                    $work->advance(new RtWorkBudget());
                }
            }
            $this->assertNotEmpty(new ReflectionProperty(WorkerClient::class, 'circleInputs')->getValue($client));
            $this->assertSame(strlen($last), socket_write($peer, $last));
            $this->assertTrue(socket_shutdown($peer, 1));
            $client->read();
            while ($work->hasWork()) {
                $this->withDaemonTruthSource(static fn () => $work->advance(new RtWorkBudget()));
            }
            $client->read();

            $this->assertTrue($client->shouldClose());
            $this->assertSame([], $row->circleSessionTokenHashes);
            $this->assertNotContains('finishVerifying', $this->executor->calls);
            $this->assertSame([], $this->windowOutcomes($client));
            $client->close();
            $this->assertSame([], new ReflectionProperty(WorkerClient::class, 'circleInputs')->getValue($client));
            $this->assertTrue($work->hasWork());
        } finally {
            $client->close();
            socket_close($peer);
            Hilos::$env = $environment;
        }
    }

    public function testNativeReadKeepsAnOrdinaryRtPrefixBeforeAFragmentedPhotograph(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $settle = null;
        $agents = $this->createMock(AgentManagerDaemon::class);
        $agents->expects($this->once())->method('handleWorkerRtSyncStream')->willReturnCallback(
            static function (RtSyncStreamOperation $operation, Closure $completion) use (&$settle): void {
                $settle = $completion;
            },
        );
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        $server = $this->circleTestServer();
        $work = $server->circleWork();
        $work->bind($loop);
        [$client, $peer] = $this->openWindowIpc($server, $agents);
        $client->attachEventLoop($loop, static function () use ($client): void {
            $client->read();
            $client->write();
        });
        try {
            $client->setRtSyncStreamWake(static function (): void {});
            $rt = RtSyncStreamOperation::fromSignalData(
                new RtSyncCreatedSignalData('notes', 'a-note', ['text' => 'an ordinary RT write']), 1,
            );
            $stream = new RtSyncStreamEncoder($rt);
            $streamFrame = new WorkerRtSyncStreamDTO(
                RtSyncStreamFrame::part(str_repeat('b', 32), 1, 0, true, $stream->nextPart(new RtWorkBudget())),
            );
            $progress = WorkerProtectedModeWindowRequestDTO::forSignal(
                new ProtectedModeProgressSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX), 1,
            );
            $passHash = StateProtectedModeRuntime::hashSessionToken('a code minted while RT waits');
            $pass = WorkerProtectedModeWindowRequestDTO::forSignal(
                new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, $passHash), 2,
            );
            $hashes = array_map(StateProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 525)));
            $data = new ProtectedModeCircleSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 1, $hashes, $row->freezeId);
            $client->windowNow = min($progress->deadlineAtMs, $pass->deadlineAtMs, $data->deadlineAtMs) - 1;
            $output = new WorkerCircleOutput(3, $data);
            $parts = [];
            while (!$output->isFinished()) {
                if (($part = $output->advance(new RtWorkBudget())) !== null) {
                    $parts[] = WorkerDaemonClient::encodeLine($part);
                }
            }

            $last = array_pop($parts);
            $first = implode('', array_map(WorkerDaemonClient::encodeLine(...), [$streamFrame, $progress, $pass, new WorkerPongDTO()]))
                . implode('', $parts) . substr($last, 0, -1);
            $this->assertGreaterThan(FreezeDispatchBudget::BYTES, strlen($first));
            $remaining = 64;
            $this->assertTrue($work->reserveTransport(FreezeDispatchBudget::BYTES - $remaining));
            $this->assertSame(strlen($first), socket_write($peer, $first));
            $this->withDaemonTruthSource($client->read(...));
            $this->assertSame(FreezeDispatchBudget::BYTES, $work->transportBudget()->usedBytes());

            $this->advanceWindowLoop($loop, 4096);
            $this->assertTrue($client->rtSyncStream()->isReading());
            $this->assertSame([], $row->circleSessionTokenHashes);
            $input = new ReflectionProperty(WorkerClient::class, 'windowInput')->getValue($client);
            $retained = new ReflectionProperty($input, 'active')->getValue($input);
            $this->assertSame($first, $retained);

            $tail = "\n" . WorkerDaemonClient::encodeLine(new WorkerPongDTO());
            $this->assertSame(strlen($tail), socket_write($peer, $tail));
            $this->advanceWindowLoop($loop, 4096);
            $this->assertFalse($client->hasPendingWrite());
            $this->assertSame([], $row->circleSessionTokenHashes);
            $held = new ReflectionProperty(WorkerClient::class, 'nativeRtHold')->getValue($client);
            $this->assertCount(3, $held);
            $this->assertSame([], $row->passHashes);
            [$preparedLine, $preparedDto] = $held->top();
            $this->assertSame($last, $preparedLine . "\n");
            $this->assertTrue($preparedDto->last);
            for ($turn = 0; $turn < 32 && $settle === null; ++$turn) {
                $client->rtSyncStream()->pump(new RtWorkBudget());
            }
            $this->assertInstanceOf(Closure::class, $settle);
            $settle(true);
            $released = new ReflectionProperty(WorkerClient::class, 'nativeRtReleases')->getValue($client);
            $this->assertSame($preparedDto, $released->top()->top()[1]);
            $this->advanceWindowLoop($loop, 4096);

            $wire = explode("\n", trim(socket_read($peer, 4096, PHP_BINARY_READ)));
            $ack = WorkerDTO::factoryWorkerDTO(array_shift($wire));
            $this->assertInstanceOf(WorkerRtSyncStreamDTO::class, $ack);
            $this->assertTrue($ack->frame->isAnswer());
            $this->assertSame(1, $ack->frame->sequence);
            $expected = '';
            foreach ([1, 2, 3] as $requestId) {
                $expected .= WorkerDaemonClient::encodeLine(new ProtectedModeWindowOutcomeDTO($requestId, DeliveryOutcome::Done));
            }
            $this->assertSame($expected, implode("\n", $wire) . "\n");
            $this->assertSame([$passHash], $row->passHashes);
            $this->assertSame(1, count(array_keys($this->executor->calls, 'announcePassIssued')));
            $this->assertSame($hashes, $row->circleSessionTokenHashes);
            $this->assertSame(1, count(array_keys($this->executor->calls, 'finishVerifying')));
        } finally {
            $client->close();
            $work->bind(null);
            $server->finishAgentRecoveries();
            $loop->close();
            socket_close($peer);
            Hilos::$env = $environment;
        }
    }

    #[TestWith([FreezeReassessmentDecision::Revoke])]
    #[TestWith([FreezeReassessmentDecision::Wait])]
    public function testNativeWriterKeepsTheOriginalShortWriteTailAcrossAChangedVerdict(FreezeReassessmentDecision $next): void
    {
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        $server = $this->circleTestServer();
        $work = $server->circleWork();
        $work->bind($loop);
        [$client, $peer] = $this->openWindowIpc($server);
        $transport = new NamedPeerTestTransport($client->getSocket(), 'worker');
        (new ReflectionProperty(AbstractClient::class, 'transport'))->setValue($client, $transport);
        $client->attachEventLoop($loop, static function (): void {});
        try {
            $decision = FreezeReassessmentDecision::Release;
            $visits = 0;
            $resume = null;
            $permissions = new FreezeWindowReassessment(
                static function () use (&$decision, &$visits): FreezeReassessmentDecision {
                    ++$visits;
                    return $decision;
                },
                static function (Closure $wake) use (&$resume): void {
                    $resume = $wake;
                },
            );
            $ordinary = new WorkerPongDTO();
            $first = new WorkerPageAccessReassessConnectionsMessageDTO(['first-tab']);
            $second = new WorkerPageAccessReassessConnectionsMessageDTO(['closed-tab']);
            $suffix = new WorkerPageAccessReassessConnectionsMessageDTO(['ordinary-tab']);
            $client->send($ordinary->toJson());
            $client->sendWindowReassessmentInTurn($first->toJson(), $permissions);
            $client->sendWindowReassessmentInTurn($second->toJson(), $permissions);
            $client->send($suffix->toJson());
            $this->assertSame(2, $visits);

            $client->write();
            $this->assertSame(WorkerDaemonClient::encodeLine($ordinary), socket_read($peer, 4096, PHP_BINARY_READ));
            $offers = [];
            $transport->onWriteOffer = static function (string $bytes) use (&$offers): void {
                $offers[] = $bytes;
            };
            $budget = $work->transportBudget();
            $offered = 8;
            $this->assertTrue($work->reserveTransport(FreezeDispatchBudget::BYTES - $budget->usedBytes() - 2 * $offered));
            $transport->writeLimitBytes = 0;
            $client->write();
            $line = WorkerDaemonClient::encodeLine($first);
            $this->assertSame([substr($line, 0, $offered)], $offers);
            $output = (new ReflectionProperty(WorkerClient::class, 'windowOutput'))->getValue($client);
            $chunks = (new ReflectionProperty($output, 'chunks'))->getValue($output);
            $this->assertSame($line, $chunks->bottom()[0]);
            $this->assertSame(strlen($line), $output->headBytes());
            $this->assertSame(3, $visits);
            $this->assertSame(FreezeDispatchBudget::BYTES, $budget->usedBytes());

            $loop->tick();
            $budget = $work->transportBudget();
            $this->assertTrue($work->reserveTransport(FreezeDispatchBudget::BYTES - $budget->usedBytes() - 2 * $offered));
            $accepted = 3;
            $transport->writeLimitBytes = $accepted;
            $client->write();
            $this->assertSame([substr($line, 0, $offered), substr($line, 0, $offered)], $offers);
            $this->assertSame(substr($line, 0, $accepted), socket_read($peer, 4096, PHP_BINARY_READ));
            $this->assertSame($line, $chunks->bottom()[0]);
            $this->assertSame(strlen($line) - $accepted, $output->headBytes());
            $this->assertSame(4, $visits);
            $this->assertSame(FreezeDispatchBudget::BYTES, $budget->usedBytes());

            $decision = $next;
            $loop->tick();
            $transport->writeLimitBytes = null;
            $client->write();
            $this->assertSame(substr($line, $accepted), socket_read($peer, 4096, PHP_BINARY_READ));
            $this->assertSame(2 * (strlen($line) - $accepted), $work->transportBudget()->usedBytes());
            $this->assertSame(4, $visits);
            $client->write();
            $this->assertTrue($work->hasWork());
            $this->assertSame(5, $visits);
            $client->write();
            $this->assertSame(WorkerDaemonClient::encodeLine($suffix), socket_read($peer, 4096, PHP_BINARY_READ));
            $this->assertFalse($client->hasPendingWrite());
            if ($next === FreezeReassessmentDecision::Wait) {
                $this->assertInstanceOf(Closure::class, $resume);
                $decision = FreezeReassessmentDecision::Release;
                $resume();
                $client->write();
                $this->assertSame(WorkerDaemonClient::encodeLine($second), socket_read($peer, 4096, PHP_BINARY_READ));
                $this->assertSame(7, $visits);
                $this->assertFalse($client->hasPendingWrite());
            } else {
                $this->assertNull($resume);
            }
        } finally {
            $client->close();
            $work->bind(null);
            $server->finishAgentRecoveries();
            $loop->close();
            socket_close($peer);
            Hilos::$env = $environment;
        }
    }

    /** A reassessment already on the native writer cannot start the following confirmed answer. */
    public function testMaintenanceEnableAnswerStartsAfterTheQueuedWindowReassessment(): void
    {
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        $server = $this->circleTestServer();
        $work = $server->circleWork();
        $work->bind($loop);
        [$client, $peer] = $this->openWindowIpc($server);
        try {
            (new ReflectionProperty(WorkerClient::class, 'isRegistered'))->setValue($client, true);
            $browser = 'operator-tab';
            $reassessment = new WorkerPageAccessReassessConnectionsMessageDTO([$browser]);
            $permission = new FreezeWindowReassessment(
                static fn (): FreezeReassessmentDecision => FreezeReassessmentDecision::Release,
                static function (): void {},
            );
            $client->sendWindowReassessmentInTurn($reassessment->toJson(), $permission);

            $answer = new DaemonAgentMessageDTO(
                HilosAgentType::HILOS_INDEX,
                new SignalDTO(
                    new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX),
                    new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                    new SignalName(HilosSignalConstants::MAINTENANCE_ENABLE_DONE),
                    new AgentSignalData(new HandoverAnswerSignalData(
                        $browser, '1', HilosSignalConstants::MAINTENANCE_ENABLE, null, null, null, null,
                    )),
                ),
                deliveryId: 1,
                deadlineAtMs: TimeHelper::nowMs() + 30_000,
            );
            $deliveries = $client->agentDeliveryChannel();
            $client->sendAgentDelivery($answer, static fn (): bool => $deliveries->unwritten($answer->addressPosition) === $answer);

            $client->write();
            $this->assertSame(WorkerDaemonClient::encodeLine($reassessment), socket_read($peer, 4096, PHP_BINARY_READ));
            $this->assertSame($answer, $deliveries->unwritten($answer->addressPosition));

            $client->write();
            $this->assertSame(WorkerDaemonClient::encodeLine($answer), socket_read($peer, 4096, PHP_BINARY_READ));
            $this->assertNull($deliveries->unwritten($answer->addressPosition));
            $this->assertNotNull($deliveries->takeReported($answer->deliveryId));
            $this->assertNull($deliveries->takeReported($answer->deliveryId));
            $this->assertFalse($client->hasPendingWrite());
        } finally {
            $client->close();
            $work->bind(null);
            $server->finishAgentRecoveries();
            $loop->close();
            socket_close($peer);
            Hilos::$env = $environment;
        }
    }

    public function testNativeEofSharesTheReleaseOfUnstartedWindowTurnsAndUnwrittenOutcomes(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $loop = new EventLoop();
        $server = $this->circleTestServer();
        $work = $server->circleWork();
        $shared = new FreezeDispatchBudget();
        $shared->peerDemand = static fn (): bool => true;
        $work->share($shared);
        $work->bind($loop);
        [$client, $peer] = $this->openWindowIpc($server);
        $client->attachEventLoop($loop, static function (): void {});
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        Logger::resetLogFile();
        Logger::setWriteLevel(LogLevel::Warning);
        ob_start();
        try {
            for ($id = 1; $id <= 3; ++$id) {
                $pass = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-' . $id);
                $this->readWorkerLines($client, $peer, WorkerProtectedModeWindowRequestDTO::forSignal($pass, $id));
            }
            $this->advanceWindowLoop($loop, 2048);
            $this->assertSame(['hash-1', 'hash-2', 'hash-3'], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
            $this->assertSame(1, count(array_keys($this->executor->calls, 'announcePassIssued', true)));
            $completed = '';
            for ($id = 1; $id <= 2; ++$id) {
                $loop->tick();
                $client->write();
                $completed .= WorkerDaemonClient::encodeLine(new ProtectedModeWindowOutcomeDTO($id, DeliveryOutcome::Done));
            }
            $this->assertSame($completed, socket_read($peer, 4096, PHP_BINARY_READ));
            $client->setRtSyncStreamWake(static function (): void {});
            $rt = new WorkerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('b', 32), 1));
            $progress = WorkerProtectedModeWindowRequestDTO::forSignal(
                new ProtectedModeProgressSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX), 4,
            );
            $this->readWorkerLines($client, $peer, $rt, $progress);
            $this->assertTrue($client->rtSyncStream()->isReading());
            $budget = $work->transportBudget();
            $this->assertTrue($work->reserveTransport(FreezeDispatchBudget::BYTES - $budget->usedBytes()));
            $pending = [];
            $widths = [];
            $called = 0;
            for ($i = 1; $i <= 40; ++$i) {
                $guard = new FreezeWindowReassessment(
                    static function () use (&$called): FreezeReassessmentDecision {
                        ++$called;
                        return FreezeReassessmentDecision::Release;
                    },
                    static function (): void {},
                );
                $pending[] = WeakReference::create($guard);
                $reassessment = new WorkerPageAccessReassessConnectionsMessageDTO(['tab-' . $i]);
                $widths[] = strlen(WorkerDaemonClient::encodeLine($reassessment));
                $client->sendWindowReassessmentInTurn($reassessment->toJson(), $guard);
            }
            unset($guard);
            $action = [];
            $client->sendActionInTurn(new WorkerPongDTO()->toJson(), 'notes', null, static function (bool $unwritten) use (&$action): void {
                $action[] = $unwritten;
            });
            $this->assertSame([], $action);
            $peerBytes = 512;
            $independent = $loop->createReadyWork(static fn () => $shared->peer($loop)->takeExact($peerBytes));
            $independent->markReady();
            $this->assertTrue(socket_shutdown($peer, 1));
            $client->read();
            $this->assertTrue($client->shouldClose());
            $client->close();
            $this->assertSame([true], $action);
            $this->assertSame('', ob_get_contents());
            $this->assertCount(40, array_filter($pending, static fn (WeakReference $ref): bool => $ref->get() !== null));

            $loop->tick();
            $remaining = count(array_filter($pending, static fn (WeakReference $ref): bool => $ref->get() !== null));
            $this->assertGreaterThan(0, $remaining);
            $this->assertLessThan(40, $remaining);
            $this->assertSame($peerBytes, $shared->peer($loop)->usedBytes());
            $releasedBytes = array_sum(array_filter($widths, static fn (int $i): bool => $pending[$i]->get() === null, ARRAY_FILTER_USE_KEY));
            $this->assertGreaterThanOrEqual($releasedBytes, $shared->worker($loop)->usedBytes());
            $this->assertLessThanOrEqual(FreezeDispatchBudget::STEPS, $shared->peer($loop)->usedSteps() + $shared->worker($loop)->usedSteps());
            $this->assertLessThanOrEqual(FreezeDispatchBudget::BYTES, $shared->peer($loop)->usedBytes() + $shared->worker($loop)->usedBytes());
            $this->advanceWindowLoop($loop);
            $this->assertSame([], array_filter($pending, static fn (WeakReference $ref): bool => $ref->get() !== null));
            $this->assertSame(0, $called);
            $this->assertSame('', socket_read($peer, 4096, PHP_BINARY_READ));
            $log = (string)ob_get_contents();
            $this->assertSame(1, substr_count($log, new ProtectedModeWindowOutcomeDTO(3, DeliveryOutcome::Done)->describe()));
            $this->assertSame(1, substr_count($log, new ProtectedModeWindowOutcomeDTO(4, DeliveryOutcome::NotDelivered)->describe()));
            $this->assertSame(2, substr_count($log, 'Protected-mode window request'));
        } finally {
            $client->close();
            $work->bind(null);
            $server->finishAgentRecoveries();
            RtNativeRetirement::advance(new RtWorkBudget());
            $loop->close();
            socket_close($peer);
            ob_end_clean();
            if ($previousLogFile !== null) {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setWriteLevel($previousLevel);
            Hilos::$env = $environment;
        }
    }

    #[TestWith([DeliveryOutcome::Done, false])]
    #[TestWith([DeliveryOutcome::Done, true])]
    #[TestWith([DeliveryOutcome::Expired, false])]
    #[TestWith([DeliveryOutcome::NotDelivered, false])]
    public function testThePreparedPhotoWaitsForOrdinaryFifoCapacityOnItsOriginalIpc(DeliveryOutcome $expected, bool $changeBasis): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $loop = new EventLoop();
        $server = $this->circleTestServer();
        $work = $server->circleWork();
        $work->bind($loop);
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        [$client, $peer] = $this->openWindowIpc($server);
        $client->attachEventLoop($loop, static function () use ($client): void {
            $client->read();
            if ($client->shouldClose()) {
                $client->close();
                return;
            }
            $client->write();
        });
        $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
        RtOrdinaryAdmission::bindSourceQueue($queue);
        $hasRoom = false;
        RtOrdinaryAdmission::consumeBy(static function () use (&$hasRoom): bool {
            return $hasRoom;
        });

        try {
            $this->withDaemonTruthSource(static fn () => $row->actions->updateProgressEpoch('pending'));
            $this->assertSame(1, $queue->pendingOperations());
            $hash = StateProtectedModeRuntime::hashSessionToken('a-verifier-session');
            $data = new ProtectedModeCircleSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 1, [$hash], $row->freezeId);
            $client->windowNow = $data->deadlineAtMs - 1;
            $part = (new WorkerCircleOutput(1, $data))->advance(new RtWorkBudget());
            $this->assertTrue($part->last);
            $line = WorkerDaemonClient::encodeLine($part);
            $this->assertSame(strlen($line), socket_write($peer, $line));
            $this->advanceWindowLoop($loop);
            $this->assertFalse($work->hasWork());
            $this->assertFalse($client->hasPendingWrite());
            $this->assertSame([], $row->circleSessionTokenHashes);
            $this->assertCount(1, new ReflectionProperty(WorkerClient::class, 'circleInputs')->getValue($client));

            if ($expected === DeliveryOutcome::Expired) {
                $client->windowNow = $data->deadlineAtMs;
            } elseif ($expected === DeliveryOutcome::NotDelivered) {
                $this->assertTrue(socket_shutdown($peer, 1));
                $this->advanceWindowLoop($loop);
                $this->assertTrue($client->shouldClose());
            }
            $hasRoom = true;
            RtOrdinaryAdmission::handOnCommitted();
            if ($changeBasis) {
                $this->withDaemonTruthSource(static fn () => $row->actions->updateProgressEpoch('revised'));
            }
            $this->advanceWindowLoop($loop);
            if ($changeBasis) {
                $this->assertSame('revised', $row->progressEpoch);
            }
            $this->assertSame(0, $queue->pendingOperations());
            $this->assertSame($expected === DeliveryOutcome::Done ? [$hash] : [], $row->circleSessionTokenHashes);
            $this->assertSame($expected === DeliveryOutcome::Done ? 1 : 0, count(array_keys($this->executor->calls, 'finishVerifying')));

            $bytes = socket_read($peer, 4096, PHP_BINARY_READ);
            if ($expected === DeliveryOutcome::NotDelivered) {
                $this->assertSame('', $bytes);
            } else {
                $this->assertSame(WorkerDaemonClient::encodeLine(new ProtectedModeWindowOutcomeDTO(1, $expected)), $bytes);
            }
            $this->assertFalse($client->hasPendingWrite());
            $this->assertSame([], new ReflectionProperty(WorkerClient::class, 'circleInputs')->getValue($client));
        } finally {
            $client->close();
            $work->bind(null);
            $server->finishAgentRecoveries();
            $loop->close();
            socket_close($peer);
            RtOrdinaryAdmission::reset();
            Hilos::$env = $environment;
        }
    }

    /**
     * @param EventLoop $loop Native loop advanced without any wall-clock wait
     * @param int $turns Upper bound for the fixture's queued work
     */
    private function advanceWindowLoop(EventLoop $loop, int $turns = 128): void
    {
        $this->withDaemonTruthSource(static function () use ($loop, $turns): void {
            for ($turn = 0; $turn < $turns; ++$turn) {
                $loop->tick();
                if (!$loop->hasReadyWork()) {
                    break;
                }
            }
        });
    }

    private function circleTestServer(): WorkerServer
    {
        return new class extends WorkerServer {
            public function __construct()
            {
            }

            protected function onStart(): void
            {
            }
        };
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheRepeatedReadyPhotographPaysForComparingItsWholePrefix(bool $changeTail): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->mode->adoptStandingFreeze();
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $server = $this->circleTestServer();
        [$client, $peer] = $this->openWindowIpc($server);
        try {
            $hashes = array_map(StateProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 150)));
            $updated = $hashes;
            if ($changeTail) {
                $updated[array_key_last($updated)] = StateProtectedModeRuntime::hashSessionToken('a-later-session');
            }
            $first = new ProtectedModeCircleSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 1, $hashes, $row->freezeId);
            $next = new ProtectedModeCircleSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 1, $updated, $row->freezeId);
            [$initialSteps, $initialBytes] = $this->sendMeasuredCircle($server, $client, $peer, 1, $first, []);
            $this->assertSame($hashes, $row->circleSessionTokenHashes);
            $installed = $row->getState()->circleHashValues();

            $this->mode->requestEnable($this->enableData());
            [$steps, $bytes] = $this->sendMeasuredCircle($server, $client, $peer, 2, $next, $hashes);

            $this->assertGreaterThan($initialSteps + count($hashes), $steps);
            $this->assertGreaterThanOrEqual($initialBytes + (count($hashes) - 1) * strlen($hashes[0]), $bytes);
            $this->assertSame($updated, $row->circleSessionTokenHashes);
            $this->assertSame($changeTail, $installed !== $row->getState()->circleHashValues());
        } finally {
            $client->close();
            socket_close($peer);
            Hilos::$env = $environment;
        }
    }

    /**
     * @param list<string> $previous The exact photograph that stays visible until this request is accepted
     * @return array{int, int} Steps and bytes paid for the photograph, excluding competing work
     */
    private function sendMeasuredCircle(
        WorkerServer $server, WindowLossWorkerClient $client, Socket $peer, int $requestId, ProtectedModeCircleSignalData $data, array $previous,
    ): array {
        $output = new WorkerCircleOutput($requestId, $data);
        $client->windowNow = $data->deadlineAtMs - 1;
        $work = $server->circleWork();
        $competingSteps = 0;
        $steps = 0;
        $bytes = 0;
        for ($turn = 0; $turn < 4096 && (!$output->isFinished() || $work->hasWork()); ++$turn) {
            if (!$work->hasWork() && ($part = $output->advance(new RtWorkBudget())) !== null) {
                $this->readWorkerLines($client, $peer, $part);
                if ($part->last) {
                    $work->enqueue((static function () use (&$competingSteps): Generator {
                        for ($step = 0; $step < 48; ++$step) {
                            yield 512;
                            ++$competingSteps;
                        }
                    })());
                }
            }
            $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES);
            $this->withDaemonTruthSource(static fn () => $work->advance($budget));
            $steps += $budget->usedSteps();
            $bytes += $budget->usedBytes();
            if ($this->windowOutcomes($client) === []) {
                $this->assertSame($previous, Hilos::$rt->hilosProtectedModeRuntime->circleSessionTokenHashes);
            } else {
                $this->assertSame(48, $competingSteps);
            }
            $this->withDaemonTruthSource($client->read(...));
        }
        $outcome = $this->readWindowOutcome($client);
        $this->assertSame($requestId, $outcome->requestId);
        $this->assertSame(DeliveryOutcome::Done, $outcome->outcome);
        $client->write();
        $answer = WorkerDaemonClient::encodeLine($outcome);
        $this->assertSame($answer, socket_read($peer, strlen($answer), PHP_BINARY_READ));

        return [$steps - $competingSteps, $bytes - $competingSteps * 512];
    }

    public function testTheMasterRetiresOnlyTheDepartedIpcInOutcomePortions(): void
    {
        Hilos::$cluster->registerProtectedMode($this->mode);
        $this->enterDirectWindowOnTheRuntimeRow();
        $progressAt = Hilos::$rt->hilosProtectedModeRuntime->progressAt;
        $server = new class extends WorkerServer {
            public function __construct()
            {
            }

            protected function onStart(): void
            {
            }
        };
        $work = [];
        $server->setDeliveryCleanup(new DeliveryCleanup(static function (Generator $losses) use (&$work): void {
            $work[] = $losses;
        }));

        $previousEnv = Hilos::$env;
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        Hilos::$env = new EnvAccessor();
        Logger::resetLogFile();
        Logger::setWriteLevel(LogLevel::Warning);
        $client = $next = null;
        ob_start();
        try {
            [$client, $peer] = $this->openWindowIpc($server);
            [$next, $nextPeer] = $this->openWindowIpc($server);
            $client->setRtSyncStreamWake(static function (): void {});
            $pass = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-a');
            $first = WorkerProtectedModeWindowRequestDTO::forSignal($pass, 1);
            $this->readWorkerLines($client, $peer, $first);
            $client->write();
            $firstAnswer = WorkerDaemonClient::encodeLine(new ProtectedModeWindowOutcomeDTO(1, DeliveryOutcome::Done));
            $this->assertSame($firstAnswer, socket_read($peer, strlen($firstAnswer), PHP_BINARY_READ));

            $second = WorkerProtectedModeWindowRequestDTO::forSignal(
                new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-b'), 2,
            );
            $stream = new WorkerRtSyncStreamDTO(RtSyncStreamFrame::skip(str_repeat('b', 32), 1));
            $progress = new ProtectedModeProgressSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
            $third = WorkerProtectedModeWindowRequestDTO::forSignal($progress, 3);
            $fourth = WorkerProtectedModeWindowRequestDTO::forSignal($progress, 4);
            $this->readWorkerLines($client, $peer, $second, $stream, $third, $fourth);
            $this->assertTrue($client->rtSyncStream()->isReading());
            $this->assertSame(
                WorkerDaemonClient::encodeLine($third) . WorkerDaemonClient::encodeLine($fourth),
                new ReflectionProperty(WorkerClient::class, 'heldForRtSyncStream')->getValue($client),
            );
            $client->writeLimit = 1;
            $client->write();
            $this->assertSame('{', socket_read($peer, 1, PHP_BINARY_READ));

            $this->assertTrue(socket_shutdown($peer, 1));
            $client->read();
            $this->assertTrue($client->shouldClose());
            $client->close();
            $this->assertSame([], new ReflectionProperty(WorkerClient::class, 'activeWindowRequests')->getValue($client));
            $this->assertSame([], new ReflectionProperty(WorkerClient::class, 'windowOutcomeWrites')->getValue($client));
            $this->assertSame('', ob_get_contents());
            $this->assertCount(1, $work);
            $this->assertTrue($server->hasPendingAgentOutcomes());
            $walk = $work[0];
            $walk->rewind();
            $this->assertSame('', ob_get_contents());

            $walk->next();
            $this->assertCount(1, explode("\n", trim((string)ob_get_contents())));
            $nextPass = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-c');
            $this->readWorkerLines($next, $nextPeer, WorkerProtectedModeWindowRequestDTO::forSignal($nextPass, 1));
            $next->write();
            $this->assertSame($firstAnswer, socket_read($nextPeer, strlen($firstAnswer), PHP_BINARY_READ));
            $this->assertTrue($walk->valid());

            $walk->next();
            $this->assertCount(2, explode("\n", trim((string)ob_get_contents())));
            $walk->next();
            $walk->next();
            $this->assertFalse($walk->valid());
            $this->assertFalse($server->hasPendingAgentOutcomes());
            $lines = explode("\n", trim((string)ob_get_contents()));
            $this->assertCount(3, $lines);
            foreach ([2 => DeliveryOutcome::Done, 3 => DeliveryOutcome::NotDelivered, 4 => DeliveryOutcome::NotDelivered] as $id => $outcome) {
                $description = new ProtectedModeWindowOutcomeDTO($id, $outcome)->describe();
                $matching = array_filter($lines, static fn (string $line): bool => str_ends_with($line, $description));
                $this->assertCount(1, $matching);
                $this->assertStringContainsString('backup:2', reset($matching));
            }

            $this->assertSame(['hash-a', 'hash-b', 'hash-c'], Hilos::$rt->hilosProtectedModeRuntime->passHashes);
            $this->assertSame($progressAt, Hilos::$rt->hilosProtectedModeRuntime->progressAt);
        } finally {
            $client?->close();
            $next?->close();
            if (isset($peer)) {
                socket_close($peer);
            }
            if (isset($nextPeer)) {
                socket_close($nextPeer);
            }
            ob_end_clean();
            if ($previousLogFile !== null) {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setWriteLevel($previousLevel);
            Hilos::$env = $previousEnv;
        }
    }

    /** @return array{WindowLossWorkerClient, Socket} Master IPC and its connected worker socket */
    private function openWindowIpc(WorkerServer $server, ?AgentManagerDaemon $agents = null): array
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        $this->assertTrue(socket_set_nonblock($sockets[0]));
        $this->assertTrue(socket_set_nonblock($sockets[1]));
        $client = new WindowLossWorkerClient($sockets[0], $agents ?? $this->createStub(AgentManagerDaemon::class), $server);
        $client->setWorkerIndex(1);

        return [$client, $sockets[1]];
    }

    private function readWorkerLines(WorkerClient $client, Socket $peer, WorkerDTO ...$messages): void
    {
        $bytes = implode('', array_map(WorkerDaemonClient::encodeLine(...), $messages));
        $this->assertSame(strlen($bytes), socket_write($peer, $bytes));
        $this->withDaemonTruthSource($client->read(...));
    }

    /**
     * @param WorkerClient $client Master ingress whose byte queue holds the original reply
     * @return ProtectedModeWindowOutcomeDTO The single window outcome sent to that IPC
     */
    private function readWindowOutcome(WorkerClient $client): ProtectedModeWindowOutcomeDTO
    {
        $outcomes = $this->windowOutcomes($client);
        $this->assertCount(1, $outcomes);
        return $outcomes[0];
    }

    /** @return list<ProtectedModeWindowOutcomeDTO> Outcomes queued to this IPC */
    private function windowOutcomes(WorkerClient $client): array
    {
        $bytes = new ReflectionProperty(WorkerClient::class, 'writeBuffer')->getValue($client);
        $outcomes = [];
        foreach (explode("\n", rtrim($bytes, "\n")) as $line) {
            if ($line === '') {
                continue;
            }
            $frame = WorkerDTO::factoryWorkerDTO($line);
            if ($frame instanceof ProtectedModeWindowOutcomeDTO) {
                $outcomes[] = $frame;
            }
        }
        return $outcomes;
    }

    public function testEnteringFreezesTheNodeAndWaitsForTheRosterBeforeSignallingTheInitiator(): void
    {
        $this->mode->requestEnable($this->enableData());

        // The roster stops over several master passes, so the node is not frozen yet: a ready
        // here would start the operation over agents that are still serving (HIL-1012).
        $this->assertSame(['enterActivating'], $this->executor->calls);
        $this->assertSame('accept-9', $this->executor->activatingAcceptKey);
        $this->assertSame(self::INITIATOR_TYPE, $this->executor->freeze?->initiatorAgentType);
        $this->assertSame(self::INITIATOR_INDEX, $this->executor->freeze?->initiatorAgentIndex);
        // Nothing to name: the freeze never leaves this node, so it carries no node id.
        $this->assertNull($this->executor->freeze?->initiatorNodeId);
    }

    public function testEnableOutcomeWaitsForRosterAndAnAlreadyExpiredRequestDoesNotStartIt(): void
    {
        $outcomes = [];
        $outcome = static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome->outcome;
        };
        $expired = new PeerRequestReply($outcome);
        $expired->handle(fn (PeerRequestReply $reply) => $this->mode->requestEnable(
            $this->enableData(),
            TimeHelper::nowMs() - 1,
            $reply,
        ));
        self::assertSame([DeliveryOutcome::Expired], $outcomes);
        self::assertSame([], $this->executor->calls);

        $held = new PeerRequestReply($outcome);
        $held->handle(function (PeerRequestReply $reply): void {
            $reply->defer();
            $this->mode->requestEnable($this->enableData(), reply: $reply);
        });
        self::assertSame([DeliveryOutcome::Expired], $outcomes);
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);

        $this->mode->onRosterStopped();

        self::assertSame([DeliveryOutcome::Expired, DeliveryOutcome::Done], $outcomes);
        self::assertSame(['enterActivating', 'enterActive'], $this->executor->calls);
    }

    #[TestWith([false, 'budget'], 'enable expires before its first FIFO turn')]
    #[TestWith([false, 'ordinary'], 'enable expires while waiting for capacity')]
    #[TestWith([true, 'ordinary'], 'disable expires while waiting for capacity')]
    #[TestWith([true, 'ordinary-verify-after-expiry'], 'verify replaces a disable whose timer observed expiry')]
    #[TestWith([true, 'ordinary-verify-before-expiry'], 'verify replaces a disable before its timer observes expiry')]
    #[TestWith([true, 'ordinary-stop'], 'a stopped roster resumes its ready after disable expires')]
    #[TestWith([true, 'cleanup'], 'deactivating still owes the terminal write')]
    #[TestWith([true, 'direct-expiry'], 'inactive cleanup expires without reserve room')]
    #[TestWith([true, 'direct-superseded'], 'a row write supersedes a live cleanup')]
    #[TestWith([true, 'direct-superseded-expired'], 'a row write supersedes a due cleanup')]
    #[TestWith([true, 'direct-replaced-expired'], 'a new disable replaces a due cleanup on the same row')]
    #[TestWith([true, 'direct-applied'], 'inactive was written before its callback crosses the deadline')]
    public function testLocalFreezeDeadlineFollowsTheFirstWriteAcrossOrdinaryRtTurns(bool $disable, string $hold): void
    {
        $direct = str_starts_with($hold, 'direct-');
        $replacedByVerify = str_starts_with($hold, 'ordinary-verify-');
        $loop = new EventLoop();
        $work = $this->circleTestServer()->circleWork();
        $work->bind($loop);
        $store = new ProtectedModeFreezeStore();
        $mode = new StandaloneProtectedMode(new DaemonProtectedModeExecutor($store, $work), $work);
        Hilos::$cluster->registerProtectedMode($mode);
        $row = Hilos::$rt->hilosProtectedModeRuntime;
        $enable = $this->enableData(
            entryMode: $direct ? StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW : StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
            freezeAttemptId: 'live-attempt',
        );
        $release = new ProtectedModeDisableSignalData(
            self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'live-attempt', releaseMode: ProtectedModeDisableSignalData::RELEASE_ATTEMPT,
        );
        $outcomes = [];
        $reasons = [];
        $answeredRequests = [];
        $now = 100;
        $issue = function (bool $disable, int $requestId = 1) use ($mode, $enable, $release, &$outcomes, &$reasons, &$answeredRequests, &$now): void {
            $reply = new PeerRequestReply(
                static function (PeerRequestOutcome $outcome) use ($requestId, &$outcomes, &$reasons, &$answeredRequests): void {
                    $outcomes[] = $outcome->outcome;
                    $reasons[] = $outcome->reason;
                    $answeredRequests[] = $requestId;
                },
                deadlineAtMs: $now + 1,
                nowMs: static function () use (&$now): int {
                    return $now;
                },
            );
            $this->withDaemonTruthSource(static fn () => $reply->handle(
                static function (PeerRequestReply $reply) use ($disable, $mode, $enable, $release): void {
                    $reply->defer();
                    if ($disable) {
                        $mode->requestDisable($release, reply: $reply);
                    } else {
                        $mode->requestEnable($enable, reply: $reply);
                    }
                },
            ));
        };
        $room = false;
        $environment = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $directory = (string)tempnam(sys_get_temp_dir(), 'hilos-freeze-deadline');
        unlink($directory);
        mkdir($directory);
        $logFile = EnvConstants::DAEMON_LOG_FILE->name;
        $previousLogFile = getenv($logFile);
        putenv($logFile . '=' . $directory . '/daemon.log');
        try {
            if ($disable) {
                if ($hold === 'ordinary-stop') {
                    $issue(false);
                } else {
                    $this->withDaemonTruthSource(static fn () => $mode->requestEnable($enable));
                }
                $this->advanceWindowLoop($loop);
                self::assertSame(
                    $direct ? StateProtectedModeRuntime::PHASE_VERIFYING : StateProtectedModeRuntime::PHASE_ACTIVATING,
                    $row->phase,
                );
            }
            if ($replacedByVerify) {
                $this->withDaemonTruthSource($mode->onRosterStopped(...));
                $this->advanceWindowLoop($loop);
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $row->phase);
            }
            if (str_starts_with($hold, 'ordinary')) {
                $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
                RtOrdinaryAdmission::bindSourceQueue($queue);
                RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
                    return $room;
                });
                $this->withDaemonTruthSource(static fn () => $row->actions->updateProgressEpoch('pending'));
                self::assertSame(1, $queue->pendingOperations());
            }
            if ($hold === 'cleanup' || $direct) {
                Hilos::$rt->mountFeatureItem(BackupRuntime::RT_ITEM, BackupRuntime::create());
                $backup = Hilos::$rt->hilosBackupRuntime;
                RtTruthSourceRegistry::registerDaemon(BackupRuntime::RT_ITEM);
                $backup->actions->markRunning('finished-backup', BackupScope::FULL);
                RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxCleanupOperations: 1));
                RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool {
                    return $room;
                });
                $backup->actions->clearRunning();
            }
            $original = $row->toArray();
            $issue($disable, 17);
            if ($direct) {
                self::assertSame(1, RtOrdinaryAdmission::owedRemovals());
                self::assertSame([], $outcomes);
                self::assertSame($original, $row->toArray());

                if ($hold === 'direct-applied') {
                    $advanceAfterWrite = static function () use ($row, &$now): void {
                        if ($row->phase === StateProtectedModeRuntime::PHASE_INACTIVE) {
                            ++$now;
                        }
                    };
                    Hilos::$rt->setProtectedModeWake($advanceAfterWrite);
                    $room = true;
                    $this->withDaemonTruthSource(RtOrdinaryAdmission::handOnCommitted(...));
                    Hilos::$rt->removeProtectedModeWake($advanceAfterWrite);
                    self::assertGreaterThan(100, $now);
                    self::assertSame([DeliveryOutcome::Done], $outcomes);
                } elseif ($hold === 'direct-replaced-expired') {
                    ++$now;
                    $issue(true);
                    self::assertSame([DeliveryOutcome::Expired], $outcomes);
                    self::assertSame(1, RtOrdinaryAdmission::owedRemovals());
                    $room = true;
                    $this->withDaemonTruthSource(RtOrdinaryAdmission::handOnCommitted(...));
                    self::assertSame([DeliveryOutcome::Expired, DeliveryOutcome::Done], $outcomes);
                } else {
                    if ($hold !== 'direct-superseded') {
                        ++$now;
                    }
                    if ($hold === 'direct-expiry') {
                        $this->fireLocalFreezeDeadline($loop);
                        self::assertSame($original, $row->toArray());
                    } else {
                        $this->withDaemonTruthSource(static fn () => $row->actions->updateProgressEpoch('revised'));
                    }
                    self::assertSame([$hold === 'direct-superseded' ? DeliveryOutcome::Refused : DeliveryOutcome::Expired], $outcomes);
                    self::assertSame([$hold === 'direct-superseded' ? DeliveryRefusalReason::FreezeMismatch : null], $reasons);
                    self::assertSame(0, RtOrdinaryAdmission::owedRemovals());
                    self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $row->phase);

                    $issue(true);
                    self::assertSame(1, RtOrdinaryAdmission::owedRemovals());
                    $room = true;
                    $this->withDaemonTruthSource(RtOrdinaryAdmission::handOnCommitted(...));
                    self::assertSame(DeliveryOutcome::Done, $outcomes[1]);
                    self::assertCount(2, $outcomes);
                }
                self::assertSame(0, RtOrdinaryAdmission::owedRemovals());
                self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $row->phase);
                return;
            }
            if ($hold === 'cleanup') {
                $this->advanceWindowLoop($loop);
                self::assertSame(StateProtectedModeRuntime::PHASE_DEACTIVATING, $row->phase);
                self::assertSame('live-attempt', $row->freezeAttemptId);
                self::assertSame(1, RtOrdinaryAdmission::owedRemovals());
                self::assertSame([], $outcomes);
                ++$now;
                $room = true;
                $this->withDaemonTruthSource(RtOrdinaryAdmission::handOnCommitted(...));
                self::assertSame(0, RtOrdinaryAdmission::owedRemovals());
                self::assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $row->phase);
                self::assertSame([DeliveryOutcome::Done], $outcomes);
                return;
            }
            if (str_starts_with($hold, 'ordinary')) {
                $this->advanceWindowLoop($loop);
                self::assertCount(1, new ReflectionProperty($work, 'windowWritesWaitingForRt')->getValue($work));
                if ($hold === 'ordinary-stop') {
                    $this->withDaemonTruthSource($mode->onRosterStopped(...));
                }
            }
            self::assertSame([], $outcomes);
            self::assertSame($original, $row->toArray());

            if ($replacedByVerify) {
                $verify = static fn () => $mode->requestVerify(new ProtectedModeVerifySignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
                $observedExpiry = $hold === 'ordinary-verify-after-expiry';
                if ($observedExpiry) {
                    ++$now;
                    $this->fireLocalFreezeDeadline($loop, turns: 1);
                    self::assertTrue($work->hasWork());
                    self::assertSame([], $answeredRequests);
                    --$now;
                    $this->withDaemonTruthSource($verify);
                } else {
                    // This owner runs before the due timer. Both run before the queued writes.
                    $loop->createReadyWork(static function () use ($verify, &$now): void {
                        $verify();
                        ++$now;
                    })->markReady();
                    $this->fireLocalFreezeDeadline($loop, turns: 1);
                    self::assertSame([], $answeredRequests);
                }
                $this->advanceWindowLoop($loop);
                self::assertSame([$observedExpiry ? DeliveryOutcome::Expired : DeliveryOutcome::Refused], $outcomes);
                self::assertSame([$observedExpiry ? null : DeliveryRefusalReason::FreezeMismatch], $reasons);
                self::assertSame([17], $answeredRequests);
                self::assertSame($original, $row->toArray());
                self::assertCount(1, new ReflectionProperty($work, 'windowWritesWaitingForRt')->getValue($work));

                $room = true;
                RtOrdinaryAdmission::handOnCommitted();
                $this->advanceWindowLoop($loop);
                self::assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $row->phase);
                self::assertSame($original[StateProtectedModeRuntime::freezeAttemptId], $row->freezeAttemptId);
                self::assertSame([17], $answeredRequests);
                return;
            }
            ++$now;
            if ($hold === 'ordinary-stop') {
                $this->fireLocalFreezeDeadline($loop);
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                self::assertSame($original, $row->toArray());
                $room = true;
                RtOrdinaryAdmission::handOnCommitted();
                $this->advanceWindowLoop($loop);
                self::assertSame([DeliveryOutcome::Expired, DeliveryOutcome::Done], $outcomes);
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $row->phase);
                return;
            }
            if ($disable) {
                $this->fireLocalFreezeDeadline($loop, turns: 1);
                // The next native portion consumes an expiry the recipient already observed.
                --$now;
                $this->advanceWindowLoop($loop);
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                self::assertCount(0, new ReflectionProperty($work, 'windowWritesWaitingForRt')->getValue($work));
                self::assertSame($original, $row->toArray());
                $issue(true);
                $this->advanceWindowLoop($loop);
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                self::assertCount(1, new ReflectionProperty($work, 'windowWritesWaitingForRt')->getValue($work));
            }
            $room = true;
            RtOrdinaryAdmission::handOnCommitted();
            $this->advanceWindowLoop($loop);
            if (!$disable) {
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                self::assertSame($original, $row->toArray());
                $issue(false);
                $this->advanceWindowLoop($loop);
            }
            if (!$disable) {
                self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $row->phase);
                self::assertSame('live-attempt', $row->freezeAttemptId);
                self::assertSame([DeliveryOutcome::Expired], $outcomes);
                ++$now;
                $this->withDaemonTruthSource($mode->onRosterStopped(...));
                $this->advanceWindowLoop($loop);
            }
            self::assertSame([DeliveryOutcome::Expired, DeliveryOutcome::Done], $outcomes);
            self::assertSame($disable ? StateProtectedModeRuntime::PHASE_INACTIVE : StateProtectedModeRuntime::PHASE_ACTIVE, $row->phase);
        } finally {
            $work->bind(null);
            $loop->close();
            RtOrdinaryAdmission::reset();
            if ($hold === 'cleanup' || $direct) {
                RtTruthSourceRegistry::unregisterDaemon(BackupRuntime::RT_ITEM);
            }
            $store->forget();
            rmdir($directory);
            putenv($previousLogFile === false ? $logFile : $logFile . '=' . $previousLogFile);
            Hilos::$env = $environment;
        }
    }

    /**
     * @param EventLoop $loop Native loop whose only timer belongs to the pending disable
     * @param int $turns Number of native portions to visit after firing it
     */
    private function fireLocalFreezeDeadline(EventLoop $loop, int $turns = 128): void
    {
        $timers = new ReflectionProperty($loop, 'timers')->getValue($loop);
        self::assertCount(1, $timers);
        reset($timers)->armAt(0.0);
        $this->advanceWindowLoop($loop, $turns);
    }

    public function testTheStoppedRosterSettlesEnableWhenTheActiveWriteFails(): void
    {
        $outcomes = [];
        $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome->outcome;
        });
        $reply->handle(function (PeerRequestReply $reply): void {
            $reply->defer();
            $this->mode->requestEnable($this->enableData(), reply: $reply);
        });
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->failEnterActive = true;

        try {
            $this->mode->onRosterStopped();
            self::fail('The failed active write must reach the roster error handler.');
        } catch (RuntimeException $failure) {
            self::assertSame('Active write failed', $failure->getMessage());
        }

        self::assertSame([DeliveryOutcome::Unknown], $outcomes);
        self::assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, Hilos::$rt->hilosProtectedModeRuntime->phase);
        self::assertSame(['enterActivating', 'enterActive'], $this->executor->calls);
    }

    public function testAnAttemptReleaseChecksTheRoundAgainWhenTheCleanupCanRun(): void
    {
        $this->executor->holdLift = true;
        $first = $this->enableData(entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, freezeAttemptId: 'first-attempt');
        $this->mode->requestEnable($first);
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        $this->withDaemonTruthSource(fn () => $view->actions->enterVerificationWindow($this->executor->freeze, 'accept-9'));

        $outcomes = [];
        $release = function (string $attempt) use (&$outcomes): void {
            $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
                $outcomes[] = $outcome;
            });
            $reply->handle(function (PeerRequestReply $reply) use ($attempt): void {
                $reply->defer();
                $this->mode->requestDisable(new ProtectedModeDisableSignalData(
                    self::INITIATOR_TYPE,
                    self::INITIATOR_INDEX,
                    expectedFreezeAttemptId: $attempt,
                    releaseMode: ProtectedModeDisableSignalData::RELEASE_ATTEMPT,
                ), reply: $reply);
            });
        };
        $release('first-attempt');
        self::assertSame([], $outcomes);

        // A second release finishes the original window and the same agent opens a new one.
        $this->executor->holdLift = false;
        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
        $this->withDaemonTruthSource(fn () => $view->actions->enterInactive());
        $this->mode->requestEnable($this->enableData(
            entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
            freezeAttemptId: 'second-attempt',
        ));
        $this->withDaemonTruthSource(fn () => $view->actions->enterVerificationWindow($this->executor->freeze, 'accept-9'));
        ($this->executor->heldLift)();

        self::assertSame(DeliveryOutcome::Refused, $outcomes[0]->outcome);
        self::assertSame(DeliveryRefusalReason::FreezeMismatch, $outcomes[0]->reason);
        self::assertSame('second-attempt', $view->freezeAttemptId);
        $release('second-attempt');
        self::assertSame(DeliveryOutcome::Done, $outcomes[1]->outcome);
    }

    public function testDirectEntrySignalsReadyWithoutWalkingTheRoster(): void
    {
        $this->mode->requestEnable($this->enableData(entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW));

        $this->assertSame(['enterVerificationWindow', 'notifyInitiatorReady'], $this->executor->calls);
    }

    public function testDirectWindowFinishesOnFirstCircleIncludingEmptyPhotograph(): void
    {
        $this->enterDirectWindowOnTheRuntimeRow();
        $this->executor->calls = [];

        $this->withDaemonTruthSource(function (): void {
            $this->mode->requestCircle($this->circleData(0, []));
            $this->mode->requestCircle($this->circleData(1, ['late-hash']));
        });

        $this->assertSame(['finishVerifying'], $this->executor->calls);
        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);
        $this->assertSame(0, Hilos::$rt?->hilosProtectedModeRuntime?->circleNamedCount);
    }

    public function testDirectWindowRepeatAnswersReadyAndCrossEntryRefuses(): void
    {
        $this->enterDirectWindowOnTheRuntimeRow();
        $this->executor->calls = [];

        $this->mode->requestEnable($this->enableData(entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW));
        $this->mode->requestEnable($this->enableData());
        $this->mode->requestEnable(new ProtectedModeEnableSignalData(
            'other-operation', 'accept-9', null, self::INITIATOR_TYPE, self::INITIATOR_INDEX, null,
            StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        ));
        $this->mode->requestEnable($this->enableData('chat', null, StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW));

        $this->assertSame(['notifyInitiatorReady'], $this->executor->calls);
        $this->assertSame(3, count($this->relay->refusedCalls));
        $this->assertSame(ProtectedModeRefusalCopy::ANOTHER_OPERATION, $this->relay->refusedCalls[0]['reason']);
        $this->assertSame(ProtectedModeRefusalCopy::ANOTHER_OPERATION, $this->relay->refusedCalls[1]['reason']);
        $this->assertSame(ProtectedModeRefusalCopy::FOREIGN_FREEZE, $this->relay->refusedCalls[2]['reason']);
    }

    public function testANewDirectRequestCannotConfirmTheEarlierWindow(): void
    {
        $first = $this->enableData(entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, freezeAttemptId: 'first-attempt');
        $this->mode->requestEnable($first);
        $view = Hilos::$rt->hilosProtectedModeRuntime;
        $this->withDaemonTruthSource(fn () => $view->actions->enterVerificationWindow($this->executor->freeze, 'accept-9'));
        $outcomes = [];
        $reply = new PeerRequestReply(static function (PeerRequestOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome;
        });
        $reply->handle(fn (PeerRequestReply $reply) => $this->mode->requestEnable(
            $this->enableData(entryMode: $first->entryMode, freezeAttemptId: 'second-attempt'), reply: $reply,
        ));

        self::assertEquals([new PeerRequestOutcome(DeliveryOutcome::Refused, DeliveryRefusalReason::FreezeConflict)], $outcomes);
        self::assertSame('first-attempt', $view->freezeAttemptId);
        self::assertSame(['enterVerificationWindow', 'notifyInitiatorReady'], $this->executor->calls);
    }

    public function testDirectWindowRejectsRefreezeAndLiftsImmediately(): void
    {
        $this->enterDirectWindowOnTheRuntimeRow();
        $this->executor->calls = [];

        $this->mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame(['enterInactive', 'finishLift'], $this->executor->calls);
    }

    public function testTheStoppedRosterMarksTheFreezeActiveAndSignalsTheInitiator(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->calls = [];

        $this->mode->onRosterStopped();

        $this->assertSame(['enterActive', 'notifyInitiatorReady'], $this->executor->calls);
    }

    public function testTheRosterStoppedByClosingTheWindowBackAnswersNobody(): void
    {
        // The close walks on activating like an entry (HIL-1128) and writes active at its end, but
        // its initiator was told ready when the freeze first took hold - a second ready would
        // restart the operation behind the operator's back.
        $this->closeTheWindowBack();
        $this->assertNull($this->executor->freeze?->freezeAttemptId);
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->calls = [];

        $this->mode->onRosterStopped();

        $this->assertSame(['enterActive'], $this->executor->calls);
    }

    public function testAnEnableDuringTheCloseWalkIsRefusedAsAnotherOperation(): void
    {
        // The row says activating while the close walks, so the same refusal an enable meets
        // during the first entry - not a ready over agents still running (HIL-1128).
        $this->closeTheWindowBack();
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->calls = [];
        $this->relay->refusedCalls = [];

        $this->mode->requestEnable($this->enableData());

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([
            [
                'agentType' => self::INITIATOR_TYPE,
                'agentIndex' => (string)self::INITIATOR_INDEX,
                'reason' => ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            ],
        ], $this->relay->refusedCalls);
    }

    public function testAnEnableAfterTheCloseWalkIsToldReady(): void
    {
        $this->closeTheWindowBack();
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->mode->onRosterStopped();
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestEnable($this->enableData());

        $this->assertSame(['notifyInitiatorReady'], $this->executor->calls);
    }

    public function testAReEntryAfterACloseOwesTheReadyAgain(): void
    {
        // The close cleared what the walk owes; an entry from the next window has to set it again,
        // or its initiator would wait for a ready that never comes.
        $this->closeTheWindowBack();
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->mode->onRosterStopped();
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->calls = [];

        $this->mode->onRosterStopped();

        $this->assertSame(['enterActive', 'notifyInitiatorReady'], $this->executor->calls);
    }

    public function testARosterStoppedUnderNoFreezeAnswersNobody(): void
    {
        $this->mode->onRosterStopped();

        $this->assertSame([], $this->executor->calls);
    }

    public function testTheRosterBackInTheWindowFinishesTheWindow(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->executor->calls = [];

        $this->mode->onRosterResumed();

        $this->assertSame(['finishVerifying'], $this->executor->calls);
    }

    public function testTheRosterBackAfterTheReleaseFinishesTheLift(): void
    {
        // A fresh row reads inactive, which is what the real executor writes before it asks for
        // the roster back.
        $this->mode->onRosterResumed();

        $this->assertSame(['finishLift'], $this->executor->calls);
    }

    public function testRepeatedEnableBeforeTheFreezeSettlesIsDropped(): void
    {
        // The fake executor writes no row, so the freeze is still on its way in - and an entry
        // run twice re-rolls the stopped-agent roster the release resumes against.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->calls = [];
        $this->relay->refusedCalls = [];

        $this->mode->requestEnable($this->enableData());

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([
            [
                'agentType' => self::INITIATOR_TYPE,
                'agentIndex' => (string)self::INITIATOR_INDEX,
                'reason' => ProtectedModeRefusalCopy::ANOTHER_OPERATION,
            ],
        ], $this->relay->refusedCalls);
    }

    public function testTheInitiatorOfASettledFreezeIsToldReadyAgainInsteadOfRefused(): void
    {
        // What an operator does after closing the verification window: the node stays frozen on
        // active precisely so another restore can run, so the enable that restore raises has to be
        // answered rather than dropped as a duplicate. Nothing is re-entered - the node is already
        // quiesced, which is the whole of what a ready asserts.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestEnable($this->enableData());

        $this->assertSame(['notifyInitiatorReady'], $this->executor->calls);
    }

    public function testEnableFromAnotherAgentUnderASettledFreezeIsDropped(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];
        $this->relay->refusedCalls = [];

        $this->mode->requestEnable($this->enableData('chat', null));

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([
            [
                'agentType' => 'chat',
                'agentIndex' => null,
                'reason' => ProtectedModeRefusalCopy::FOREIGN_FREEZE,
            ],
        ], $this->relay->refusedCalls);
    }

    public function testEnableInsideTheVerificationWindowEntersAgainAndWaitsForTheRoster(): void
    {
        $this->mode->requestEnable($this->enableData(freezeAttemptId: 'attempt-first'));
        $this->assertSame('attempt-first', $this->executor->freeze?->freezeAttemptId);
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->executor->calls = [];

        $enable = new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-second',
            initiatorSessionTokenHash: 'session-hash-second',
            initiatorAgentType: self::INITIATOR_TYPE,
            initiatorAgentIndex: self::INITIATOR_INDEX,
            initiatorNodeId: null,
            freezeAttemptId: 'attempt-second',
        );
        $this->mode->requestEnable($enable);

        $this->assertSame(['enterActivating'], $this->executor->calls);
        $this->assertSame('accept-second', $this->executor->activatingAcceptKey);
        $this->assertSame('session-hash-second', $this->executor->activatingSessionTokenHash);
        $this->assertSame('restore', $this->executor->freeze?->operation);
        $this->assertSame('attempt-second', $this->executor->freeze?->freezeAttemptId);
    }

    public function testTheRosterStoppedAfterEnteringAgainSignalsTheInitiatorReady(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->mode->requestEnable(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-second',
            initiatorSessionTokenHash: 'session-hash-second',
            initiatorAgentType: self::INITIATOR_TYPE,
            initiatorAgentIndex: self::INITIATOR_INDEX,
            initiatorNodeId: null,
        ));
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->calls = [];

        $this->mode->onRosterStopped();

        $this->assertSame(['enterActive', 'notifyInitiatorReady'], $this->executor->calls);
    }

    public function testAReleaseDuringTheRepeatWalkLeavesTheReadyUnsent(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->executor->calls = [];

        $this->mode->requestEnable(new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-second',
            initiatorSessionTokenHash: 'session-hash-second',
            initiatorAgentType: self::INITIATOR_TYPE,
            initiatorAgentIndex: self::INITIATOR_INDEX,
            initiatorNodeId: null,
        ));
        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
        $this->mode->onRosterStopped();

        $this->assertSame(['enterActivating', 'enterDeactivating', 'enterInactive'], $this->executor->calls);
    }

    public function testEnableInsideTheVerificationWindowFromAnotherAgentIsRefused(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->executor->calls = [];
        $this->relay->refusedCalls = [];

        $this->mode->requestEnable($this->enableData('chat', null));

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([
            [
                'agentType' => 'chat',
                'agentIndex' => null,
                'reason' => ProtectedModeRefusalCopy::FOREIGN_FREEZE,
            ],
        ], $this->relay->refusedCalls);
    }

    public function testInitiatorReleasesTheFreeze(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame(['enterDeactivating', 'enterInactive'], $this->executor->calls);
    }

    public function testReleaseFromAnotherAgentIsDropped(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestDisable($this->disableData('chat', null));

        $this->assertSame([], $this->executor->calls);
    }

    public function testReleaseWithoutAnActiveFreezeIsDropped(): void
    {
        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame([], $this->executor->calls);
    }

    public function testTheInitiatorOpensTheVerificationWindow(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestVerify(new ProtectedModeVerifySignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame(['enterVerifying'], $this->executor->calls);
    }

    public function testVerifyFromAnotherAgentIsDropped(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestVerify(new ProtectedModeVerifySignalData('chat', null));

        $this->assertSame([], $this->executor->calls);
    }

    public function testVerifyFromTheWrongPhaseIsDropped(): void
    {
        // The row is left at activating, which is where a freeze sits before every node has
        // quiesced: there is no finished operation to verify yet.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX, activate: false);
        $this->executor->calls = [];

        $this->mode->requestVerify(new ProtectedModeVerifySignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame([], $this->executor->calls);
    }

    public function testAPassIsRecordedOnlyInsideTheWindow(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $pass = new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-a');

        // Active, not verifying: nobody may be let in yet.
        $this->mode->requestPass($pass);
        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->passHashes);

        $this->enterVerifyingOnTheRuntimeRow();
        $this->withDaemonTruthSource(fn() => $this->mode->requestPass($pass));

        $this->assertSame(['hash-a'], Hilos::$rt?->hilosProtectedModeRuntime?->passHashes);
    }

    public function testCodeAdmissionUsesTheLocalExecutor(): void
    {
        $this->mode->requestAdmit('pass-hash', 'verifier-hash');

        $this->assertSame(['admitVerifier'], $this->executor->calls);
    }

    public function testOnlyTheFirstPassIsAnnouncedToTheFrozenBrowsers(): void
    {
        // Zero-to-one is the only step that changes anything on a stub: it swaps the sentence
        // saying nothing has been minted for the code field. A second mint would broadcast to
        // every frozen browser to tell them what they are already showing.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->executor->calls = [];

        $this->withDaemonTruthSource(function (): void {
            $this->mode->requestPass(new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-a'));
            $this->mode->requestPass(new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-b'));
        });

        $this->assertSame(['hash-a', 'hash-b'], Hilos::$rt?->hilosProtectedModeRuntime?->passHashes);
        $this->assertSame(['announcePassIssued'], $this->executor->calls);
    }

    public function testAPassRefusedOutsideTheWindowAnnouncesNothing(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestPass(new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-a'));

        $this->assertSame([], $this->executor->calls);
    }

    public function testTheCircleIsWrittenWholeOnTheSettledFreeze(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);

        $this->withDaemonTruthSource(fn() => $this->mode->requestCircle($this->circleData(2, ['hash-a', 'hash-b'])));

        $this->assertSame(['hash-a', 'hash-b'], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);
        $this->assertSame(2, Hilos::$rt?->hilosProtectedModeRuntime?->circleNamedCount);
    }

    public function testASecondPhotographOfTheCircleReplacesTheFirst(): void
    {
        // The write is a list rather than an entry, so a relay that arrives twice cannot double
        // the hall - which is what makes the frame safe to resend at all.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);

        $this->withDaemonTruthSource(function (): void {
            $this->mode->requestCircle($this->circleData(2, ['hash-a', 'hash-b']));
            $this->mode->requestCircle($this->circleData(2, ['hash-a', 'hash-b']));
        });

        $this->assertSame(['hash-a', 'hash-b'], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);
    }

    public function testACircleFromAnotherAgentIsDropped(): void
    {
        // The payload names browsers the window will let in unasked, so an agent that did not
        // freeze the node could otherwise walk anybody it liked into a restored system.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);

        $this->mode->requestCircle($this->circleData(1, ['hash-a'], 'chat', null));

        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);
        $this->assertSame(0, Hilos::$rt?->hilosProtectedModeRuntime?->circleNamedCount);
    }

    public function testACircleArrivingInsideTheWindowIsDropped(): void
    {
        // The photograph belongs to the freeze, taken before the database was replaced; one
        // offered later was read from the restored database and names whoever it now holds.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();

        $this->mode->requestCircle($this->circleData(1, ['hash-a']));

        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);
    }

    public function testTheInitiatorStampsTheProgressMarkOnTheRow(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];
        $this->assertNull(Hilos::$rt?->hilosProtectedModeRuntime?->progressAt);

        $before = time();
        $this->withDaemonTruthSource(fn() => $this->mode->requestProgress($this->progressData(
            self::INITIATOR_TYPE,
            self::INITIATOR_INDEX,
        )));

        $stamped = Hilos::$rt?->hilosProtectedModeRuntime?->progressAt;
        $this->assertNotNull($stamped);
        $this->assertGreaterThanOrEqual($before, $stamped);
        // The mark moves nothing: it is the one request that reports rather than asks.
        $this->assertSame([], $this->executor->calls);
    }

    public function testProgressFromAnotherAgentIsDropped(): void
    {
        // An agent that did not freeze the node could otherwise keep a hung operation looking
        // alive for as long as it liked, which is the one thing the mark exists to expose.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);

        $this->withDaemonTruthSource(fn() => $this->mode->requestProgress($this->progressData('chat', null)));

        $this->assertNull(Hilos::$rt?->hilosProtectedModeRuntime?->progressAt);
    }

    public function testProgressUnderNoFreezeIsDroppedWithoutWriting(): void
    {
        // A restore marks its acceptance before the freeze exists and its outcome after the
        // freeze has lifted; both are honest reports with nowhere to land, and neither is an
        // error. Run without the truth source on purpose: reaching the row here would throw.
        $this->mode->requestProgress($this->progressData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertNull(Hilos::$rt?->hilosProtectedModeRuntime?->progressAt);
        $this->assertSame([], $this->executor->calls);
    }

    public function testOpeningTheVerificationWindowCountsAsProgress(): void
    {
        // Otherwise the window would be reported stuck the moment it opened, for the silence of
        // the operation that just ended. It gets a full threshold of its own instead.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);

        $before = time();
        $this->enterVerifyingOnTheRuntimeRow();

        $stamped = Hilos::$rt?->hilosProtectedModeRuntime?->progressAt;
        $this->assertNotNull($stamped);
        $this->assertGreaterThanOrEqual($before, $stamped);
    }

    public function testTheInitiatorClosesTheWindowBackToAFullFreeze(): void
    {
        // The close is an entry (HIL-1128): the same freeze, and the accept key and the session
        // hash the row already carries, so the next window lets the same operator in.
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(
            self::INITIATOR_TYPE,
            self::INITIATOR_INDEX,
            acceptKey: 'accept-on-row',
            sessionTokenHash: 'session-hash-on-row',
        );
        $this->enterVerifyingOnTheRuntimeRow();
        $this->executor->calls = [];

        $this->mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame(['enterActivating'], $this->executor->calls);
        $this->assertSame('restore', $this->executor->freeze?->operation);
        $this->assertSame(self::INITIATOR_TYPE, $this->executor->freeze?->initiatorAgentType);
        $this->assertSame('accept-on-row', $this->executor->activatingAcceptKey);
        $this->assertSame('session-hash-on-row', $this->executor->activatingSessionTokenHash);
    }

    public function testRefreezeOutsideTheWindowIsDropped(): void
    {
        $this->mode->requestEnable($this->enableData());
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->executor->calls = [];

        $this->mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame([], $this->executor->calls);
    }

    public function testWithoutAMountedRuntimeRowTheModeNeitherEntersNorReportsReady(): void
    {
        // Fail-closed: the initiator waits for ready before it destroys anything, so refusing to
        // enter ends that wait with a reason instead of letting it run over a live system.
        Hilos::$rt = null;
        $this->relay->refusedCalls = [];

        $this->mode->requestEnable($this->enableData());

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([
            [
                'agentType' => self::INITIATOR_TYPE,
                'agentIndex' => (string)self::INITIATOR_INDEX,
                'reason' => ProtectedModeRefusalCopy::NO_RUNTIME_ROW,
            ],
        ], $this->relay->refusedCalls);
    }

    public function testARestoredFreezeIsReleasedByItsRecordedInitiator(): void
    {
        // The live failure (HIL-1510): the switch that held the freeze died with the master, and its
        // successor dropped the release of the very agent the row names - nothing but a hand on the
        // freeze file could open the node.
        $this->restartUnder(StateProtectedModeRuntime::PHASE_ACTIVE);

        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame(['enterDeactivating', 'enterInactive'], $this->executor->calls);
    }

    public function testARestoredFreezeStillRefusesAnotherAgent(): void
    {
        // The adoption rebuilds the identity from the row, it does not waive it: a stranger cannot
        // open, close or mint into a freeze it did not start, restart or no restart.
        $this->restartUnder(StateProtectedModeRuntime::PHASE_ACTIVE);

        $this->mode->requestDisable($this->disableData('chat', null));
        $this->mode->requestVerify(new ProtectedModeVerifySignalData('chat', null));
        $this->enterVerifyingOnTheRuntimeRow();
        $this->withDaemonTruthSource(fn() => $this->mode->requestPass(new ProtectedModePassSignalData('chat', null, 'hash-a')));

        $this->assertSame([], $this->executor->calls);
        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->passHashes);
    }

    public function testTheRecordedInitiatorOpensAndMintsIntoARestoredFreeze(): void
    {
        $this->restartUnder(StateProtectedModeRuntime::PHASE_ACTIVE);

        $this->mode->requestVerify(new ProtectedModeVerifySignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
        $this->assertSame(['enterVerifying'], $this->executor->calls);

        $this->enterVerifyingOnTheRuntimeRow();
        $this->executor->calls = [];
        $this->withDaemonTruthSource(fn() => $this->mode->requestPass(
            new ProtectedModePassSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX, 'hash-a'),
        ));

        $this->assertSame(['hash-a'], Hilos::$rt?->hilosProtectedModeRuntime?->passHashes);
        $this->assertSame(['announcePassIssued'], $this->executor->calls);
    }

    public function testAnEnableOverARestoredFreezeIsAnsweredAsOverAStandingOne(): void
    {
        // The row is not overwritten by a fresh entry: its initiator is told ready, as over any
        // freeze that stands on active, and anyone else is refused with the reason that names it.
        $this->restartUnder(StateProtectedModeRuntime::PHASE_ACTIVE);

        $this->mode->requestEnable($this->enableData());
        $this->mode->requestEnable($this->enableData('chat', null));

        $this->assertSame(['notifyInitiatorReady'], $this->executor->calls);
        $this->assertSame([
            [
                'agentType' => 'chat',
                'agentIndex' => null,
                'reason' => ProtectedModeRefusalCopy::FOREIGN_FREEZE,
            ],
        ], $this->relay->refusedCalls);
    }

    public function testARestoredDirectWindowTakesNoSecondCircleAndLiftsAtOnce(): void
    {
        // The restart burned the circle the window admitted, and its one photograph counts as taken:
        // a late one would admit nobody new and re-send window frames to browsers that read the
        // state on their handshake anyway.
        $this->restartUnder(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
        );

        $this->withDaemonTruthSource(fn() => $this->mode->requestCircle($this->circleData(1, ['late-hash'])));
        $this->assertSame([], $this->executor->calls);
        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->circleSessionTokenHashes);

        $this->mode->requestEnable($this->enableData(entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW));
        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame(['notifyInitiatorReady', 'enterInactive', 'finishLift'], $this->executor->calls);
    }

    public function testARestoredUnfinishedEntryOwesNobodyAReady(): void
    {
        // The operation that waited for this ready did not survive the restart, so a roster stop
        // reaching the row marks it active and tells nobody to run. Verify still refuses by phase,
        // and the release is the way out.
        $this->restartUnder(StateProtectedModeRuntime::PHASE_ACTIVATING);

        $this->mode->requestVerify(new ProtectedModeVerifySignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
        $this->mode->onRosterStopped();
        $this->assertSame(['enterActive'], $this->executor->calls);

        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame(['enterActive', 'enterDeactivating', 'enterInactive'], $this->executor->calls);
    }

    public function testAnIdleRowAdoptsNothing(): void
    {
        // The ordinary start, which the adoption must not disturb: a stray release is still dropped,
        // and the next entry is an entry.
        $this->restartUnder(StateProtectedModeRuntime::PHASE_INACTIVE);

        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
        $this->assertSame([], $this->executor->calls);

        $this->mode->requestEnable($this->enableData());
        $this->assertSame(['enterActivating'], $this->executor->calls);
    }

    public function testARowNamingNoInitiatorIsNotAdopted(): void
    {
        // Nobody to authorize a request against, so nobody may drive it; the watchdog reports the
        // freeze as stuck and the operator ends it.
        $this->restartUnder(StateProtectedModeRuntime::PHASE_ACTIVE, initiatorAgentType: null);

        $this->mode->requestDisable($this->disableData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));

        $this->assertSame([], $this->executor->calls);
    }

    /**
     * Mounts the framework-owned protected mode runtime row, as a real project boot does.
     */
    private function mount(): void
    {
        Hilos::$rt = new StandaloneProtectedModeTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
    }

    /**
     * Records the initiator identity on the runtime row, standing in for the real executor's write.
     *
     * The release is authorized against the row rather than against the machine's own memory, so
     * with a fake executor the test has to put there what {@see DaemonProtectedModeExecutor::enterActivating()}
     * would have written. It writes through the same item actions the real executor uses, which is
     * why the daemon truth source is registered for the length of the write and dropped after: a
     * test that wrote the row any other way would stop proving the release path reads what the
     * executor actually leaves behind.
     *
     * @param string $agentType Initiator agent type to record
     * @param ?int $agentIndex Initiator agent index to record
     * @param bool $activate Whether to advance the row to active, as a completed entry does
     * @param ?string $acceptKey Initiator accept key to record, none by default
     * @param ?string $sessionTokenHash Initiator session token hash to record, none by default
     */
    private function recordInitiatorOnTheRuntimeRow(
        string $agentType,
        ?int $agentIndex,
        bool $activate = true,
        ?string $acceptKey = null,
        ?string $sessionTokenHash = null,
    ): void {
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($view === null) {
            $this->fail('The protected mode runtime row is not mounted.');
        }

        $this->withDaemonTruthSource(function () use ($view, $agentType, $agentIndex, $activate, $acceptKey, $sessionTokenHash): void {
            $view->actions->enterActivating(
                new ProtectedModeQuiesceData('restore', $agentType, $agentIndex, null, $sessionTokenHash),
                $acceptKey,
            );
            if ($activate) {
                $view->actions->enterActive();
            }
        });
    }

    /**
     * Restarts the node on a freeze row: the memory goes, the row comes back from disk, and a new
     * switch is built over it and adopts it, in the order {@see DaemonManager} runs them.
     *
     * A new switch rather than the old one told something, because the freeze the old one held in
     * memory is exactly what a restarted master no longer has. The row is put back through the same
     * restore the daemon runs at boot, so the adoption reads what that rule keeps, and an inactive
     * row is not put back at all, as at boot.
     *
     * @param string $phase Phase the node went down on
     * @param string $entryMode How the freeze was entered
     * @param ?string $initiatorAgentType Initiator agent the row records, the test's initiator by default
     * @throws InvalidFormatException When the fixture row is not one the state can be built from
     */
    private function restartUnder(
        string $phase,
        string $entryMode = StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
        ?string $initiatorAgentType = self::INITIATOR_TYPE,
    ): void {
        $this->mount();
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($view === null) {
            $this->fail('The protected mode runtime row is not mounted.');
        }

        if ($phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $row = StateProtectedModeRuntime::fromRow([
                StateProtectedModeRuntime::phase => $phase,
                StateProtectedModeRuntime::entryMode => $entryMode,
                StateProtectedModeRuntime::operation => 'restore',
                StateProtectedModeRuntime::initiatorAgentType => $initiatorAgentType,
                StateProtectedModeRuntime::initiatorAgentIndex => self::INITIATOR_INDEX,
                StateProtectedModeRuntime::passHashes => [],
                StateProtectedModeRuntime::admittedSessionTokenHashes => [],
                StateProtectedModeRuntime::circleSessionTokenHashes => [],
                StateProtectedModeRuntime::circleNamedCount => 0,
                StateProtectedModeRuntime::circlePhotographed => false,
                StateProtectedModeRuntime::enteredFromBrowser => false,
            ]);
            $this->withDaemonTruthSource(static fn() => $view->actions->restoreFromDisk($row));
        }

        $this->mode = new StandaloneProtectedMode($this->executor);
        $this->mode->adoptStandingFreeze();
    }

    /**
     * Enters the freeze, opens the verification window and closes it back, as the initiator does.
     *
     * Ends with the close asked for: the fake executor writes no row, so the caller puts on it
     * whatever phase the walk has reached.
     */
    private function closeTheWindowBack(): void
    {
        $this->mode->requestEnable($this->enableData(freezeAttemptId: 'attempt-first'));
        $this->recordInitiatorOnTheRuntimeRow(self::INITIATOR_TYPE, self::INITIATOR_INDEX);
        $this->enterVerifyingOnTheRuntimeRow();
        $this->mode->requestRefreeze(new ProtectedModeRefreezeSignalData(self::INITIATOR_TYPE, self::INITIATOR_INDEX));
    }

    /**
     * Moves the row into the verification window, standing in for the real executor's write.
     */
    private function enterVerifyingOnTheRuntimeRow(): void
    {
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($view === null) {
            $this->fail('The protected mode runtime row is not mounted.');
        }

        $this->withDaemonTruthSource(static fn() => $view->actions->enterVerifying());
    }

    /** @param string $operation Operation installed in the direct window */
    private function enterDirectWindowOnTheRuntimeRow(string $operation = 'restore'): void
    {
        $this->mode->requestEnable($this->enableData(entryMode: StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW));
        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        if ($view === null) {
            $this->fail('The protected mode runtime row is not mounted.');
        }

        $this->withDaemonTruthSource(static fn() => $view->actions->enterVerificationWindow(
            new ProtectedModeQuiesceData($operation, self::INITIATOR_TYPE, self::INITIATOR_INDEX, null, null),
            'accept-9',
        ));
    }

    /**
     * Runs a write with the daemon registered as the runtime truth source, and drops it after.
     *
     * The row refuses a write from anyone else, and the registration is process-wide, so it is
     * held for exactly the length of the write rather than for the length of the test.
     *
     * @param callable(): void $write Write to run as the truth source
     */
    private function withDaemonTruthSource(callable $write): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        try {
            $write();
        } finally {
            RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        }
    }

    /**
     * @param string $agentType Agent type asking to enter, the recorded initiator by default
     * @param ?int $agentIndex Agent index asking to enter
     * @param string $entryMode Entry variant
     * @param ?string $freezeAttemptId ID minted for the enable, if available
     * @return ProtectedModeEnableSignalData Enable request of the single-node initiator
     */
    private function enableData(
        string $agentType = self::INITIATOR_TYPE,
        ?int $agentIndex = self::INITIATOR_INDEX,
        string $entryMode = StateProtectedModeRuntime::ENTRY_MODE_FREEZE,
        ?string $freezeAttemptId = null,
    ): ProtectedModeEnableSignalData {
        return new ProtectedModeEnableSignalData(
            operation: 'restore',
            initiatorAcceptKey: 'accept-9',
            initiatorSessionTokenHash: null,
            initiatorAgentType: $agentType,
            initiatorAgentIndex: $agentIndex,
            initiatorNodeId: null,
            entryMode: $entryMode,
            freezeAttemptId: $freezeAttemptId,
        );
    }

    /**
     * @param int $namedCount How many people the circle named at the freeze
     * @param list<string> $sessionTokenHashes Session token hashes of the members who were online
     * @param string $agentType Agent type that photographed the circle, the recorded initiator by default
     * @param ?int $agentIndex Agent index that photographed the circle
     * @return ProtectedModeCircleSignalData Circle photograph of that agent
     */
    private function circleData(
        int $namedCount,
        array $sessionTokenHashes,
        string $agentType = self::INITIATOR_TYPE,
        ?int $agentIndex = self::INITIATOR_INDEX,
    ): ProtectedModeCircleSignalData {
        return new ProtectedModeCircleSignalData($agentType, $agentIndex, $namedCount, $sessionTokenHashes);
    }

    /**
     * @param string $agentType Agent type reporting the progress
     * @param ?int $agentIndex Agent index reporting the progress
     * @return ProtectedModeProgressSignalData Progress mark of that agent
     */
    private function progressData(string $agentType, ?int $agentIndex): ProtectedModeProgressSignalData
    {
        return new ProtectedModeProgressSignalData(
            initiatorAgentType: $agentType,
            initiatorAgentIndex: $agentIndex,
        );
    }

    /**
     * @param string $agentType Agent type asking for the release
     * @param ?int $agentIndex Agent index asking for the release
     * @return ProtectedModeDisableSignalData Release request of that agent
     */
    private function disableData(string $agentType, ?int $agentIndex): ProtectedModeDisableSignalData
    {
        return new ProtectedModeDisableSignalData(
            initiatorAgentType: $agentType,
            initiatorAgentIndex: $agentIndex,
        );
    }
}

final class StandaloneProtectedModeTestRtContext extends RtContext
{
    /**
     * Registers no project runtime state: the framework mount supplies the freeze row.
     */
    public function configure(): void
    {
    }
}

/** Records actual cohort predicates before handing their unmodified decisions to the native queues. */
final class WindowNoticeTestServer extends WebSocketServer
{
    /** @var list<string> Original live addresses visited by the paid cohort */
    public array $visited = [];

    public function __construct()
    {
        parent::__construct('127.0.0.1', 0);
    }

    public function attach(WebSocketClient $client): void
    {
        $this->addClient($client);
    }

    public function localClientSignals(
        SignalName $name, SignalDataInterface $data, Closure $include, ?string $sessionTokenHash = null, ?Generator $preparation = null,
    ): LocalClientSignalBatch {
        return parent::localClientSignals($name, $data, function (WebSocketClient $client) use ($include): bool {
            $this->visited[] = $client->acceptKey;
            return $include($client);
        }, $sessionTokenHash, $preparation);
    }

    protected function onStart(): void
    {
    }

    protected function onCreateClient($socket): WebSocketClient
    {
        return new DeliveryTestClient($socket);
    }
}

/** An IPC whose transport can stop partway through an outcome line. */
final class WindowLossWorkerClient extends WorkerClient
{
    public ?int $writeLimit = null;
    public ?int $windowNow = null;

    protected function protectedModeWindowNowMs(): int
    {
        return $this->windowNow ?? parent::protectedModeWindowNowMs();
    }

    protected function bytesToWrite(): string
    {
        return substr(parent::bytesToWrite(), 0, $this->writeLimit);
    }
}

/**
 * Recording fake of the local-node port: captures the transitions and the freeze descriptor.
 */
final class FakeStandaloneExecutor implements ProtectedModeExecutor
{
    /** @var array<string> Ordered method names invoked */
    public array $calls = [];

    public bool $failEnterActive = false;
    public bool $holdLift = false;
    public ?Closure $heldLift = null;

    /** @var ?string Accept key passed to the most recent enterActivating call */
    public ?string $activatingAcceptKey = null;

    /** @var ?ProtectedModeQuiesceData Freeze descriptor passed to the most recent enterActivating call */
    public ?ProtectedModeQuiesceData $freeze = null;

    /** @var ?string Session token hash passed to the most recent enterActivating call */
    public ?string $activatingSessionTokenHash = null;

    public function bootstrapFreezeId(string $freezeId): void
    {
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->bootstrapFreezeId($freezeId);
    }

    /** @param ?LocalFreezeState $target Locally earned freeze state */
    public function importLocalFreeze(?LocalFreezeState $target, ?RtPreparedDraft $prepared = null): void
    {
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->importLocalFreeze($target, $prepared);
    }

    /**
     * @param Closure $onComplete Unused on standalone
     */
    public function catchUpLocalDatabase(Closure $onComplete): void
    {
        $this->calls[] = 'catchUpLocalDatabase';
    }

    public function enterActivating(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
        ?RtPreparedDraft $prepared = null,
    ): void {
        $this->calls[] = 'enterActivating';
        $this->activatingAcceptKey = $initiatorAcceptKey;
        $this->activatingSessionTokenHash = $freeze->initiatorSessionTokenHash;
        $this->freeze = $freeze;
    }

    public function enterVerificationWindow(
        ProtectedModeQuiesceData $freeze,
        ?string $initiatorAcceptKey,
    ): void {
        $this->calls[] = 'enterVerificationWindow';
        $this->freeze = $freeze;
    }

    public function enterActive(): void
    {
        $this->calls[] = 'enterActive';
        if ($this->failEnterActive) {
            throw new RuntimeException('Active write failed');
        }
    }

    public function enterDeactivating(): void
    {
        $this->calls[] = 'enterDeactivating';
    }

    /** @param bool $deferCircleAccess Whether a clustered roster must return before applying circle access */
    public function enterVerifying(bool $deferCircleAccess = false): void
    {
        $this->calls[] = 'enterVerifying';
    }

    /** Records the standalone replay port if called separately. */
    public function resumeStoppedRoster(): void
    {
        $this->calls[] = 'resumeStoppedRoster';
    }

    public function finishVerifying(?FreezeWindowNotification $notification = null): void
    {
        $this->calls[] = 'finishVerifying';
    }

    public function announceVerifierCircle(string $freezeId): void
    {
        $this->calls[] = 'announceVerifierCircle';
    }

    public function announcePassIssued(): void
    {
        $this->calls[] = 'announcePassIssued';
    }

    public function admitVerifier(string $sessionTokenHash): void
    {
        $this->calls[] = 'admitVerifier';
    }

    public function enterInactive(?Closure $canLift = null, ?Closure $onApplied = null, ?Closure $onRejected = null): void
    {
        $this->calls[] = 'enterInactive';
        $apply = static function () use ($canLift, $onApplied, $onRejected): void {
            if ($canLift === null || $canLift()) {
                $onApplied?->__invoke();
            } else {
                $onRejected?->__invoke();
            }
        };
        if ($this->holdLift) {
            $this->heldLift = $apply;
        } else {
            $apply();
        }
    }

    public function finishLift(): void
    {
        $this->calls[] = 'finishLift';
    }

    public function notifyInitiatorReady(?string $freezeId = null): void
    {
        $this->calls[] = 'notifyInitiatorReady';
    }
}

/**
 * Recording fake of the initiator relay port: captures ready and refusal notices.
 */
final class FakeStandaloneInitiatorRelay implements ProtectedModeInitiatorRelay
{
    /** @var list<array{agentType: string, agentIndex: ?string}> */
    public array $readyCalls = [];

    /** @var list<array{agentType: string, agentIndex: ?string, reason: string}> */
    public array $refusedCalls = [];

    public function deliverProtectedModeReady(string $agentType, ?string $agentIndex, ?string $freezeId): void
    {
        $this->readyCalls[] = [
            'agentType' => $agentType,
            'agentIndex' => $agentIndex,
        ];
    }

    public function deliverProtectedModeRefused(string $agentType, ?string $agentIndex, string $reason): void
    {
        $this->refusedCalls[] = [
            'agentType' => $agentType,
            'agentIndex' => $agentIndex,
            'reason' => $reason,
        ];
    }
}
