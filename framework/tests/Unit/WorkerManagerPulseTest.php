<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Daemon\Exception\InvalidWorkerIdException;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Exception\Base\BrokenPipeException;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Socket;

final class WorkerManagerPulseTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private ?string $previousAgent;
    private PulseAgent $agent;
    private PulseManager $worker;
    private PulseDaemonConnection $client;
    private Socket $peer;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        $this->previousAgent = ExecutionContext::currentAgentId();
        $this->agent = new PulseAgent();
        $this->worker = new PulseManager($this->agent);
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $this->peer] = $pair;
        socket_set_nonblock($socket);
        socket_set_nonblock($this->peer);
        $this->client = new PulseDaemonConnection($socket);
        $this->worker->useLink($this->client);
    }

    protected function tearDown(): void
    {
        $this->client->close();
        socket_close($this->peer);
        Hilos::$sr = $this->previousRouter;
        ExecutionContext::setCurrentAgentId($this->previousAgent);
        parent::tearDown();
    }

    public function testRegistrationSendsTheLaunchFromTheWorkerArguments(): void
    {
        $worker = new PulseManager($this->agent, ['worker.php', '--worker-id=1', '--monopolistic', '--launch=17']);
        $worker->useLink($this->client);
        new ReflectionMethod(WorkerManager::class, 'connectToDaemon')->invoke($worker);
        $this->client->write();
        self::assertSame((new WorkerRegisterDTO(1, true, 17))->toJson() . "\n", socket_read($this->peer, 8192));
    }

    public function testManagerConstructedWithoutArgumentsCannotRegister(): void
    {
        $this->expectException(InvalidWorkerIdException::class);
        new ReflectionMethod(WorkerManager::class, 'connectToDaemon')->invoke($this->worker);
    }

    public function testOnStartWorkReadsItsWholeDeclarationBehindThePong(): void
    {
        socket_write($this->peer, (new WorkerPingDTO())->toJson() . "\n");
        $this->client->read();
        $this->worker->handleDaemonMessage($this->client->getNextMessage());
        $bytes = null;
        $this->agent->onStartWork = function () use (&$bytes): void {
            $bytes = socket_read($this->peer, 8192);
        };
        $this->worker->handleDaemonMessage(new AgentStartDTO($this->agent->getId()));
        self::assertSame("{\"type\":\"worker_pong\"}\n"
            . "{\"type\":\"worker_long_operation\",\"agentId\":\"pulse_agent\",\"what\":\"copy\",\"seconds\":3}\n", $bytes);
    }

    public function testPartialWritesDrainTheSameSocketBeforeWorkStarts(): void
    {
        $this->worker->handleDaemonMessage(new AgentStartDTO($this->agent->getId()));
        $this->client->write();
        socket_read($this->peer, 8192);
        self::assertTrue(socket_set_option($this->client->getSocket(), SOL_SOCKET, SO_SNDBUF, 4096));
        $prefix = ['queued' => str_repeat('x', 65536)];
        $this->client->send($prefix);
        $received = '';
        $waits = 0;
        $this->client->beforeWrite = function () use (&$waits, &$received): void {
            if (++$waits > 1) {
                $received .= socket_read($this->peer, 131072);
            }
        };
        $this->agent->perform('copy', 100, function () use (&$received): void {
            $received .= socket_read($this->peer, 131072);
        });
        self::assertGreaterThan(1, $waits);
        self::assertSame(json_encode($prefix) . "\n"
            . "{\"type\":\"worker_long_operation\",\"agentId\":\"pulse_agent\",\"what\":\"copy\",\"seconds\":100}\n", $received);
    }

    public function testShutdownMarkedDuringTheFinalWriteIsObservedBeforeWork(): void
    {
        $this->worker->handleDaemonMessage(new AgentStartDTO($this->agent->getId()));
        $this->client->onWritten = function (): void {
            $this->client->signals = [SIGTERM];
        };
        $this->expectException(AgentException::class);
        $this->agent->perform('copy', 100, static fn () => self::fail('Entered work after shutdown was marked'));
    }

    #[TestWith(['closed'])]
    #[TestWith(['replaced'])]
    #[TestWith(['stopping'])]
    public function testADeclarationInterruptedDuringFlushDoesNotEnterWork(string $reason): void
    {
        $this->worker->handleDaemonMessage(new AgentStartDTO($this->agent->getId()));
        $this->client->beforeWrite = function () use ($reason): void {
            match ($reason) {
                'closed' => $this->client->close(),
                'replaced' => $this->worker->useLink(new WorkerDaemonClient()),
                'stopping' => $this->worker->handleShutdown(),
            };
        };
        $this->expectException(AgentException::class);
        $this->agent->perform('copy', 100, static fn () => self::fail('Entered work after an interrupted declaration'));
    }

    public function testSocketWriteFailureRefusesTheDeclarationWithItsCause(): void
    {
        $this->worker->handleDaemonMessage(new AgentStartDTO($this->agent->getId()));
        self::assertTrue(socket_shutdown($this->client->getSocket(), 1));
        try {
            $this->agent->perform('copy', 3, static fn () => self::fail('Entered work after a broken write'));
            self::fail('The declaration should have failed');
        } catch (AgentException $failure) {
            self::assertInstanceOf(BrokenPipeException::class, $failure->getPrevious());
        }
    }

    public function testOverrunEscapesOnlyThePhysicalWarningLine(): void
    {
        $this->worker->handleDaemonMessage(new AgentStartDTO($this->agent->getId()));
        $this->client->write();
        socket_read($this->peer, 8192);
        $label = "copy a\r\nb";
        $result = $this->agent->perform($label, 2, function (): int {
            $this->agent->now += 4;
            return 42;
        });
        $wire = json_decode(socket_read($this->peer, 8192), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($label, $wire['what']);
        self::assertSame(["long operation 'copy a\\r\\nb' declared 2s, took 4s"], $this->agent->warnings);
        self::assertSame(42, $result);
    }

    public function testFailedWarningWriterPreservesTheWorkOutcomeAndReleasesTheDeclaration(): void
    {
        $this->agent->failWarnings = true;
        $result = $this->agent->perform('copy', 2, function (): int {
            $this->agent->now += 3;
            return 42;
        });
        self::assertSame(42, $result);
        $original = new RuntimeException('copy failed');
        try {
            $this->agent->perform('copy', 2, function () use ($original): never {
                $this->agent->now += 3;
                throw $original;
            });
            self::fail('Lost the exception thrown by the work');
        } catch (RuntimeException $reported) {
            self::assertSame($original, $reported);
        }
        self::assertCount(2, $this->agent->warnings);
        self::assertTrue($this->agent->perform('next', 1, static fn () => true));
    }

    public function testUnboundWorkReturnsItsResultAndWarnsUsingElapsedTime(): void
    {
        $result = $this->agent->perform('copy', 2, function (): int {
            $this->agent->now += 3;
            return 42;
        });
        self::assertSame(42, $result);
        self::assertSame(["long operation 'copy' declared 2s, took 3s"], $this->agent->warnings);
        $failure = new RuntimeException('copy failed');
        try {
            $this->agent->perform('copy', 5, static fn () => throw $failure);
            self::fail('Lost the exception thrown by the work');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(1, $this->agent->perform('again', 3, static fn () => 1));
    }

    public function testNestedDeclarationIsRefusedAndTheNextOperationMayStart(): void
    {
        try {
            $this->agent->perform('outer', 1, fn () => $this->agent->perform('inner', 2, static fn () => self::fail()));
            self::fail('Accepted a nested long operation');
        } catch (AgentException $failure) {
            self::assertSame('nested long operation', $failure->getMessage());
        }
        self::assertTrue($this->agent->perform('next', 1, static fn () => true));
    }

    #[TestWith(['', 2.0])]
    #[TestWith(['copy', 0.0])]
    public function testUnboundOperationValidatesBeforeEnteringWork(string $label, float $seconds): void
    {
        $this->expectException(AgentException::class);
        $this->agent->perform($label, $seconds, static fn () => self::fail());
    }
}

final class PulseAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'pulse_agent';
    public float $now = 100.0;
    public ?Closure $onStartWork = null;
    public array $warnings = [];
    public bool $failWarnings = false;

    public function perform(string $what, float $seconds, Closure $work): mixed
    {
        return $this->longOperation($what, $seconds, $work);
    }

    public function onStart(): void
    {
        if ($this->onStartWork !== null) {
            $this->perform('copy', 3, $this->onStartWork);
        }
    }

    public function onStop(): void
    {
    }

    protected function logAgentWarning(string $message): void
    {
        $this->warnings[] = $message;
        if ($this->failWarnings) {
            throw new RuntimeException('Warning stream is closed');
        }
    }

    protected function longOperationTime(): float
    {
        return $this->now;
    }
}

final class PulseManager extends WorkerManager
{
    public function __construct(private readonly PulseAgent $agent, array $argv = [])
    {
        parent::__construct(1, $argv);
    }

    public function useLink(WorkerDaemonClient $client): void
    {
        $this->daemonClient = $client;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        return new class ($this->agent) extends AgentManager {
            public function __construct(private readonly PulseAgent $agent)
            {
            }

            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                return $this->agent;
            }
        };
    }
}

final class PulseDaemonConnection extends WorkerDaemonClient
{
    public ?Closure $beforeWrite = null;
    public ?Closure $onWritten = null;
    public array $signals = [];

    public function write(): void
    {
        parent::write();
        $this->onWritten?->__invoke();
    }

    public function consumeProcessSignals(): array
    {
        $signals = $this->signals;
        $this->signals = [];
        return $signals;
    }

    public function __construct(Socket $socket)
    {
        $this->socket = $socket;
        $this->state = DaemonConnectionState::CONNECTED;
    }

    public function awaitWritable(float $timeoutSeconds): void
    {
        $this->beforeWrite?->__invoke();
    }
}
