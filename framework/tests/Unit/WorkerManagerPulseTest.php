<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\Exception\InvalidWorkerIdException;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbReHydrateSignalData;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Socket\Exception\Base\BrokenPipeException;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydrateMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\WorkerSilenceWatch;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\Utils\WorkerTickFailureLog;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;

final class WorkerManagerPulseTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private ?string $previousAgent;
    private string $logFile = '';
    private PulseAgent $agent;
    private PulseManager $worker;
    private PulseDaemonConnection $client;
    private Socket $peer;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousAgent = ExecutionContext::currentAgentId();
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-worker-pulse');
        Logger::setLogFile($this->logFile);
        WorkerTickFailureLog::reset();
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
        Hilos::$browser = $this->previousBrowser;
        SourceInterestRegistry::readsWhatItMounts();
        Logger::resetLogFile();
        WorkerTickFailureLog::reset();
        ExecutionContext::setCurrentAgentId($this->previousAgent);
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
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

    public function testSilentLongOperationSendsPongAndClearsMasterBusyBeforeIdleWait(): void
    {
        $worker = $this->startLoopWorker();
        $this->agent->onTickWork = function (): void {
            $this->agent->perform('advance publication', 5.0, static fn (): bool => true);
        };

        $framesAtWait = [];
        $pendingAtWait = null;
        $worker->onAwaitDaemonWork = function (PulseLoopManager $manager) use (&$framesAtWait, &$pendingAtWait): void {
            $framesAtWait = $this->readPeerFrames();
            $pendingAtWait = $this->client->hasPendingWrite();
            $manager->handleShutdown();
        };

        $worker->run();

        self::assertSame([], $worker->containedFailures);
        self::assertSame(1, $worker->awaitCalls);
        self::assertSame(0, $worker->sleepCalls);
        self::assertFalse($pendingAtWait);
        self::assertCount(2, $framesAtWait);
        self::assertInstanceOf(WorkerLongOperationDTO::class, $framesAtWait[0]);
        self::assertSame($this->agent->getId(), $framesAtWait[0]->agentId);
        self::assertSame('advance publication', $framesAtWait[0]->what);
        self::assertSame(5.0, $framesAtWait[0]->seconds);
        self::assertInstanceOf(WorkerPongDTO::class, $framesAtWait[1]);

        $watch = new WorkerSilenceWatch();
        $now = 10.0;
        foreach ($framesAtWait as $frame) {
            if ($frame instanceof WorkerLongOperationDTO) {
                $watch->declared($now, $frame->seconds, $frame->agentId, $frame->what, 1_000_000);
                self::assertNotNull($watch->busy());
            } else {
                $watch->frameReceived($now);
            }
            $now += 0.001;
        }
        self::assertNull($watch->busy());
    }

    public function testLongOperationFollowedByQueuedFrameSkipsExtraPong(): void
    {
        $worker = $this->startLoopWorker();
        $this->agent->onTickWork = function (): void {
            $this->agent->perform('publish batch', 5.0, function (): void {
                Hilos::$sr->queueSignal(
                    new SignalSource(SignalSource::AGENT, $this->agent->getType()),
                    new SignalType(SignalTypeConstants::DB_REHYDRATE),
                    new SignalName('rehydrate'),
                    new DbReHydrateSignalData($this->agent->getId()),
                );
            });
            $this->agent->onTickWork = null;
        };

        $frames = [];
        $offsetWhileBuffered = null;
        $offsetAfterWrite = null;
        $pendingOnSleep = null;
        $pendingAtWait = null;

        $worker->onSleepWithPreciseTiming = function () use (&$frames, &$offsetWhileBuffered, &$pendingOnSleep): void {
            $pendingOnSleep = $this->client->hasPendingWrite();
            $offsetWhileBuffered = $this->client->queuedWriteOffset();
            array_push($frames, ...$this->readPeerFrames());
        };
        $worker->onAwaitDaemonWork = function (PulseLoopManager $manager) use (&$frames, &$offsetAfterWrite, &$pendingAtWait): void {
            $pendingAtWait = $this->client->hasPendingWrite();
            $offsetAfterWrite = $this->client->queuedWriteOffset();
            array_push($frames, ...$this->readPeerFrames());
            $manager->handleShutdown();
        };

        $worker->run();

        self::assertSame([], $worker->containedFailures);
        self::assertSame(1, $worker->sleepCalls);
        self::assertSame(1, $worker->awaitCalls);
        self::assertTrue($pendingOnSleep);
        self::assertFalse($pendingAtWait);
        self::assertSame($offsetWhileBuffered, $offsetAfterWrite);
        self::assertCount(2, $frames);
        self::assertInstanceOf(WorkerLongOperationDTO::class, $frames[0]);
        self::assertInstanceOf(WorkerDbReHydrateMessageDTO::class, $frames[1]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testSilentLongOperationWhoseWorkThrowsStillSendsPong(bool $caughtByAgent): void
    {
        $worker = $this->startLoopWorker();
        $this->agent->onTickWork = function () use ($caughtByAgent): void {
            $work = static fn (): never => throw new RuntimeException('step failed');
            if ($caughtByAgent) {
                try {
                    $this->agent->perform('failing step', 5.0, $work);
                } catch (RuntimeException) {
                }
                return;
            }
            $this->agent->perform('failing step', 5.0, $work);
        };

        $framesAtWait = [];
        $pendingAtWait = null;
        $worker->onAwaitDaemonWork = function (PulseLoopManager $manager) use (&$framesAtWait, &$pendingAtWait): void {
            $framesAtWait = $this->readPeerFrames();
            $pendingAtWait = $this->client->hasPendingWrite();
            $manager->handleShutdown();
        };

        $worker->run();

        self::assertCount($caughtByAgent ? 0 : 1, $worker->containedFailures);
        self::assertSame(1, $worker->awaitCalls);
        self::assertSame(0, $worker->sleepCalls);
        self::assertFalse($pendingAtWait);
        self::assertCount(2, $framesAtWait);
        self::assertInstanceOf(WorkerLongOperationDTO::class, $framesAtWait[0]);
        self::assertInstanceOf(WorkerPongDTO::class, $framesAtWait[1]);

        $watch = new WorkerSilenceWatch();
        $watch->declared(10.0, $framesAtWait[0]->seconds, $framesAtWait[0]->agentId, $framesAtWait[0]->what, 1_000_000);
        self::assertNotNull($watch->busy());
        $watch->frameReceived(10.001);
        self::assertNull($watch->busy());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTwoLongOperationsInOneIterationOnlyClearWhenTheLastIsSilent(bool $firstSendsFrame): void
    {
        $worker = $this->startLoopWorker();
        $this->agent->onTickWork = function () use ($firstSendsFrame): void {
            if ($firstSendsFrame) {
                $this->agent->perform('first', 2.0, function (): void {
                    $this->client->send(new WorkerAgentStoppedDTO($this->agent->getId()));
                });
                $this->agent->perform('second', 3.0, static fn (): bool => true);
            } else {
                $this->agent->perform('first', 2.0, static fn (): bool => true);
                $this->agent->perform('second', 3.0, function (): void {
                    $this->client->send(new WorkerAgentStoppedDTO($this->agent->getId()));
                });
            }
            $this->agent->onTickWork = null;
        };

        $frames = [];
        $worker->onSleepWithPreciseTiming = function () use (&$frames): void {
            array_push($frames, ...$this->readPeerFrames());
        };
        $worker->onAwaitDaemonWork = function (PulseLoopManager $manager) use (&$frames): void {
            array_push($frames, ...$this->readPeerFrames());
            $manager->handleShutdown();
        };

        $worker->run();

        self::assertSame([], $worker->containedFailures);
        self::assertSame(1, $worker->awaitCalls);
        self::assertFalse($this->client->hasPendingWrite());
        if ($firstSendsFrame) {
            self::assertSame(0, $worker->sleepCalls);
            self::assertCount(4, $frames);
            self::assertInstanceOf(WorkerLongOperationDTO::class, $frames[0]);
            self::assertSame('first', $frames[0]->what);
            self::assertInstanceOf(WorkerAgentStoppedDTO::class, $frames[1]);
            self::assertInstanceOf(WorkerLongOperationDTO::class, $frames[2]);
            self::assertSame('second', $frames[2]->what);
            self::assertInstanceOf(WorkerPongDTO::class, $frames[3]);
            return;
        }

        self::assertSame(1, $worker->sleepCalls);
        self::assertCount(3, $frames);
        self::assertInstanceOf(WorkerLongOperationDTO::class, $frames[0]);
        self::assertSame('first', $frames[0]->what);
        self::assertInstanceOf(WorkerLongOperationDTO::class, $frames[1]);
        self::assertSame('second', $frames[1]->what);
        self::assertInstanceOf(WorkerAgentStoppedDTO::class, $frames[2]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeferredWriteTurnBehindCircleHoldsClearUntilTurnDrains(bool $cancelTurns): void
    {
        $worker = $this->startLoopWorker();
        $this->agent->onTickWork = function () use ($cancelTurns): void {
            $this->agent->perform('copy', 5.0, static fn (): bool => true);
            $deadlineAtMs = $cancelTurns ? 1 : TimeHelper::nowMs() + 60_000;
            $photo = new ProtectedModeCircleSignalData(
                $this->agent->getType(),
                null,
                $cancelTurns ? 0 : 1,
                $cancelTurns ? [] : ['hash-1'],
                'freeze-1',
                $deadlineAtMs,
            );
            $openCircle = $this->client->prepareCircle($photo, $this->client->nextWindowRequestId());
            $openCircle($this->client);

            if ($cancelTurns) {
                $requestId = $this->client->nextProtectedModeRequestId();
                $enable = new ProtectedModeEnableSignalData('restore', null, null, $this->agent->getType(), null, null);
                $this->client->sendProtectedModeRequest(
                    new WorkerProtectedModeEnableDTO($enable, $requestId, TimeHelper::nowMs() + 60_000),
                );
                self::assertFalse($this->client->retireProtectedModeRequest($requestId));
                $this->client->writeGroupAttempt(
                    'canceled-group',
                    WorkerDaemonClient::encodeLine(new WorkerAgentStoppedDTO($this->agent->getId())),
                );
            }
            $this->agent->onTickWork = null;
        };

        $framesDuringSleep = [];
        $framesAtWait = [];
        $worker->onSleepWithPreciseTiming = function () use (&$framesDuringSleep): void {
            self::assertTrue($this->client->hasPendingWrite());
            $batch = $this->readPeerFrames();
            foreach ($batch as $frame) {
                self::assertNotInstanceOf(WorkerPongDTO::class, $frame);
            }
            array_push($framesDuringSleep, ...$batch);
        };
        $worker->onAwaitDaemonWork = function (PulseLoopManager $manager) use (&$framesAtWait): void {
            self::assertFalse($this->client->hasPendingWrite());
            $framesAtWait = $this->readPeerFrames();
            $manager->handleShutdown();
        };

        $worker->run();

        self::assertSame([], $worker->containedFailures);
        self::assertSame(1, $worker->awaitCalls);
        self::assertCount(1, $framesDuringSleep);
        self::assertInstanceOf(WorkerLongOperationDTO::class, $framesDuringSleep[0]);
        if ($cancelTurns) {
            self::assertSame(3, $worker->sleepCalls);
            self::assertCount(1, $framesAtWait);
            self::assertInstanceOf(WorkerPongDTO::class, $framesAtWait[0]);
            return;
        }

        self::assertSame(1, $worker->sleepCalls);
        self::assertCount(1, $framesAtWait);
        self::assertInstanceOf(WorkerProtectedModeCircleDTO::class, $framesAtWait[0]);
    }

    public function testShutdownAfterSilentLongOperationSkipsPong(): void
    {
        $worker = $this->startLoopWorker();
        $this->agent->onTickWork = function () use ($worker): void {
            $this->agent->perform('advance publication', 5.0, static fn (): bool => true);
            $worker->handleShutdown();
        };

        $worker->run();

        self::assertSame([], $worker->containedFailures);
        self::assertSame(0, $worker->awaitCalls);
        self::assertSame(0, $worker->sleepCalls);
        self::assertFalse($this->client->hasPendingWrite());
        $frames = $this->readPeerFrames();
        self::assertCount(1, $frames);
        self::assertInstanceOf(WorkerLongOperationDTO::class, $frames[0]);
    }

    private function startLoopWorker(): PulseLoopManager
    {
        $worker = new PulseLoopManager($this->agent, $this->client);
        $worker->handleDaemonMessage(new AgentStartDTO($this->agent->getId()));
        while ($this->client->hasPendingWrite()) {
            $this->client->write();
        }
        $this->readPeerFrames();
        return $worker;
    }

    /** @return list<WorkerDTO> */
    private function readPeerFrames(): array
    {
        $raw = '';
        while (true) {
            $read = [$this->peer];
            $write = [];
            $except = [];
            $ready = socket_select($read, $write, $except, 0, 0);
            self::assertNotFalse($ready);
            if ($ready === 0) {
                break;
            }
            $chunk = socket_read($this->peer, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $raw .= $chunk;
        }
        if ($raw === '') {
            return [];
        }
        self::assertStringEndsWith("\n", $raw);
        $frames = [];
        foreach (explode("\n", substr($raw, 0, -1)) as $line) {
            $frames[] = WorkerDTO::factoryWorkerDTO($line);
        }
        return $frames;
    }
}

final class PulseAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'pulse_agent';
    public float $now = 100.0;
    public ?Closure $onStartWork = null;
    public ?Closure $onTickWork = null;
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

    public function onTick(): void
    {
        $this->onTickWork?->__invoke();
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

final class PulseLoopManager extends WorkerManager
{
    public ?Closure $onAwaitDaemonWork = null;
    public ?Closure $onSleepWithPreciseTiming = null;
    public int $awaitCalls = 0;
    public int $sleepCalls = 0;
    /** @var list<ContainedFailure> */
    public array $containedFailures = [];

    public function __construct(private readonly PulseAgent $agent, private readonly WorkerDaemonClient $client)
    {
        parent::__construct(1);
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

    protected function connectToDaemon(): void
    {
        $this->daemonClient = $this->client;
    }

    protected function setupErrorHandling(): void
    {
    }

    protected function setupSignalHandlers(): void
    {
    }

    protected function checkDaemonLiveness(float $loopStartTime): void
    {
    }

    protected function onTickFailure(ContainedFailure $failure): void
    {
        $this->containedFailures[] = $failure;
    }

    protected function waitTime(): float
    {
        return 1000.0;
    }

    protected function awaitDaemonWork(float $deadline): void
    {
        $this->awaitCalls++;
        if ($this->onAwaitDaemonWork !== null) {
            ($this->onAwaitDaemonWork)($this);
            return;
        }
        $this->shouldExit = true;
    }

    protected function sleepWithPreciseTiming(float $loopStartTime, int $targetLoopTimeMicroseconds = 10000): void
    {
        $this->sleepCalls++;
        if ($this->onSleepWithPreciseTiming !== null) {
            ($this->onSleepWithPreciseTiming)($this);
            return;
        }
        $this->shouldExit = true;
    }

    protected function cleanup(): void
    {
        $property = new ReflectionProperty(WorkerManager::class, 'rtPassWake');
        $wake = $property->getValue($this);
        if ($wake !== null) {
            RtRowArena::process()->unbindPassWake($wake);
            $property->setValue($this, null);
        }
    }
}
