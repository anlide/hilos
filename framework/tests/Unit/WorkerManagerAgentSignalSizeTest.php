<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeProgressSignalData;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeProgressDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Helpers\TimeHelper;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Socket;

final class WorkerManagerAgentSignalSizeTest extends TestCase
{
    #[TestWith([4_194_304, false, 'sender'])]
    #[TestWith([4_194_304, true, 'sender'])]
    #[TestWith([4_194_305, false, 'sender'])]
    #[TestWith([4_194_305, true, 'sender'])]
    #[TestWith([4_194_305, false, null])]
    public function testTheCompleteSignalLineFitsOrIsRefusedBeforeItsTurn(int $bytes, bool $behindRt, ?string $sender): void
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        $client = new class ($pair[0]) extends WorkerDaemonClient {
            public function __construct(Socket $socket)
            {
                $this->socket = $socket;
                $this->state = DaemonConnectionState::CONNECTED;
            }
        };
        $peer = socket_export_stream($pair[1]);
        self::assertIsResource($peer);
        self::assertTrue(stream_set_blocking($peer, false));
        $previousRouter = Hilos::$sr;
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousLevel = Logger::writeLevel();
        Logger::resetLogFile();
        Logger::setWriteLevel(LogLevel::Warning);
        ob_start();
        try {
            $worker = $this->worker($client);
            $rtLine = '';
            if ($behindRt) {
                $stream = new RtSyncStreamChannel(
                    static function (RtSyncStreamFrame $part) use ($client, &$rtLine): void {
                        $frame = new WorkerRtSyncStreamDTO($part);
                        $rtLine .= $frame->toJson() . "\n";
                        $client->send($frame);
                    },
                    static fn (): null => null,
                    static fn (): null => null,
                );
                new ReflectionProperty(WorkerManager::class, 'rtSyncStream')->setValue($worker, $stream);
                $stream->send(new RtSyncCreatedSignalData('notes', '1', ['title' => 'Draft']));
            }

            $note = new WorkerManagerAgentSignalSizeTestNote();
            $source = new SignalSource($sender === null ? SignalSource::WORKER : SignalSource::AGENT, $sender);
            $signal = new SignalDTO($source, new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('note'), new AgentSignalData($note));
            $frame = new WorkerAgentMessageDTO($sender, $signal, $sender === null ? null : 1);
            $note->text .= str_repeat('a', $bytes - strlen($frame->toJson() . "\n"));
            $line = $frame->toJson() . "\n";
            self::assertSame($bytes, strlen($line));
            $note->encodings = 0;
            Hilos::$sr->queueSignalEnvelope($signal);
            new ReflectionMethod(WorkerManager::class, 'dispatchSignals')->invoke($worker);
            $accepted = $bytes === 4_194_304;
            $warning = (string)ob_get_contents();
            if ($accepted) {
                self::assertSame('', $warning);
            } elseif ($sender === null) {
                self::assertMatchesRegularExpression('/^\[[^\n]+?\] (?:WARNING:|\[WARNING\]) Signal note refused: too_large\n\z/', $warning);
            } else {
                $prefix = preg_quote(Logger::AGENT_LOG_MARKER . $sender . '|WARNING|', '/');
                self::assertMatchesRegularExpression('/^' . $prefix . '\[[^\n]+?\] Signal note refused: too_large\n\z/', $warning);
            }
            self::assertSame($accepted && !$behindRt, $client->hasPendingWrite());
            if ($behindRt) {
                while ($stream->pump(new RtWorkBudget())) {
                }
                self::assertNotSame('', $rtLine);
            }
            $received = '';
            while ($client->hasPendingWrite()) {
                $client->write();
                $chunk = stream_get_contents($peer);
                self::assertIsString($chunk);
                self::assertNotSame('', $chunk);
                $received .= $chunk;
            }
            self::assertSame('', stream_get_contents($peer));
            self::assertSame($accepted ? $rtLine . $line : $rtLine, $received);
            self::assertSame($warning, ob_get_contents());
            self::assertSame(1, $note->encodings);
            self::assertTrue($client->isConnected());
        } finally {
            ob_end_clean();
            if ($previousLogFile !== null) {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setWriteLevel($previousLevel);
            Hilos::$sr = $previousRouter;
            $client->close();
            fclose($peer);
        }
    }

    public function testTheWorkerQueuesAWindowRequestWithItsOriginalDeadline(): void
    {
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        $this->assertTrue(socket_set_nonblock($sockets[0]));
        $this->assertTrue(socket_set_nonblock($sockets[1]));
        $client = new class ($sockets[0]) extends WorkerDaemonClient {
            public function __construct(Socket $socket)
            {
                $this->socket = $socket;
                $this->state = DaemonConnectionState::CONNECTED;
            }
        };
        $previousRouter = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        Hilos::$cluster = null;
        try {
            $worker = $this->worker($client);
            $deadline = TimeHelper::nowMs() - 1;
            $signal = new ProtectedModeProgressSignalData('sender', null, 'freeze-1', 'epoch-2', $deadline);
            Hilos::$sr->queueSignal(
                new SignalSource(SignalSource::AGENT, 'sender'),
                new SignalType(SignalTypeConstants::PROTECTED_MODE_PROGRESS),
                new SignalName(SignalTypeConstants::PROTECTED_MODE_PROGRESS),
                $signal,
            );

            new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($worker);
            $client->write();

            $line = socket_read($sockets[1], 4096, PHP_BINARY_READ);
            $this->assertIsString($line);
            $frame = WorkerDTO::factoryWorkerDTO($line);
            $this->assertInstanceOf(WorkerProtectedModeProgressDTO::class, $frame);
            $this->assertSame(1, $frame->requestId);
            $this->assertSame($deadline, $frame->deadlineAtMs);
            $this->assertSame('freeze-1', $frame->data->freezeId);
            $this->assertSame('epoch-2', $frame->data->progressEpoch);
        } finally {
            $client->markShouldClose();
            $client->getNextMessage();
            $client->close();
            socket_close($sockets[1]);
            Hilos::$cluster = $previousCluster;
            Hilos::$sr = $previousRouter;
        }
    }

    /**
     * @param WorkerDaemonClient $client Connected worker end of the IPC pair
     * @return WorkerManager Worker with a running sender and the normal dispatch queue
     */
    private function worker(WorkerDaemonClient $client): WorkerManager
    {
        $roster = $this->getMockBuilder(AgentManager::class)->onlyMethods(['createAgent'])->getMock();
        $roster->addAgent('sender', $this->createStub(AgentInterface::class));
        return new class ($client, $roster) extends WorkerManager {
            public function __construct(WorkerDaemonClient $client, private readonly AgentManager $roster)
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
                return $this->roster;
            }
        };
    }
}

/** Counts payload encodings on the real dispatch path, including a write that waited for RT. */
final class WorkerManagerAgentSignalSizeTestNote extends SignalData
{
    public string $text = 'Résumé ';
    public int $encodings = 0;

    public function toArray(): array
    {
        ++$this->encodings;
        return ['text' => $this->text];
    }
}
