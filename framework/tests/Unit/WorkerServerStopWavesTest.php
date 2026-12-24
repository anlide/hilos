<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Agent\Daemon\AgentStartSink;
use Hilos\Socket\Server\AbstractServer;
use ReflectionMethod;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\DTO\AgentMessageDTOInterface;
use Hilos\Core\Agent\Exception\AgentDaemonCreationFailedException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Process;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * A node's stop in two waves (HIL-1154): the worker of an agent that stops after the others - the
 * node's analytics journal - is held until the others are gone, then its agent is stopped over
 * the connection, and only then the worker gets SIGTERM.
 */
final class WorkerServerStopWavesTest extends TestCase
{
    private const int PLAIN_WORKER = 1;

    private const int JOURNAL_WORKER = 2;

    protected function setUp(): void
    {
        StopWavesTestLog::$events = [];
    }

    public function testAStaleMasterCannotDetachTheReplacementStopBarrierCue(): void
    {
        $server = $this->buildServer(withJournal: true);
        $oldWakes = 0;
        $newWakes = 0;
        $old = static function () use (&$oldWakes): void {
            $oldWakes++;
        };
        $new = static function () use (&$newWakes): void {
            $newWakes++;
        };
        $server->setStopDispatchWake($old);
        $server->setStopDispatchWake($new);
        $server->removeStopDispatchWake($old);
        $server->stop();
        $this->workerLeaves($server, $this->regularKey());
        $server->advance();
        self::assertNotNull($server->pendingStopDispatch());
        self::assertSame(0, $oldWakes);
        self::assertSame(1, $newWakes);
        $server->removeStopDispatchWake($new);
        $server->setStopDispatchWake($old);
        self::assertSame(1, $oldWakes, 'An open barrier is announced to the newly bound master');
        $server->removeStopDispatchWake($old);
        $server->advance();
        self::assertSame(1, $oldWakes);
        self::assertSame(1, $newWakes);
    }

    public function testTheHeldWorkerWaitsForTheOthersAndItsAgentStopsBeforeItsSigterm(): void
    {
        $server = $this->buildServer(withJournal: true);

        $server->stop();
        $this->assertSame(['sigterm:' . self::PLAIN_WORKER], StopWavesTestLog::$events);

        // The first wave is still running: nothing moves.
        $server->advance();
        $server->advance();
        $this->assertSame(['sigterm:' . self::PLAIN_WORKER], StopWavesTestLog::$events);

        $this->workerLeaves($server, $this->regularKey());

        // The pass in which the last of the first wave left only notes it: its frames go out at its end.
        $server->advance();
        $this->assertSame(['sigterm:' . self::PLAIN_WORKER], StopWavesTestLog::$events);

        $server->advance();
        $server->advance();
        $server->advance();
        $this->assertSame([
            'sigterm:' . self::PLAIN_WORKER,
            'agent_stop:' . HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            'sigterm:' . self::JOURNAL_WORKER,
        ], StopWavesTestLog::$events);
    }

    /** The master queues its final connection records while the held journal worker is still alive. */
    public function testMasterConnectionClosuresAreQueuedBeforeTheJournalAgentStop(): void
    {
        $previousCollector = Hilos::$ac;
        $previousRouter = Hilos::$sr;
        Hilos::$ac = new AnalyticsCollector();
        Hilos::$sr = new SignalRouter();
        try {
            Hilos::$ac->openWsConnection('stop-wave-accept', null);
            Hilos::$ac->openPageSession('stop-wave-accept', 'chat');
            $server = $this->buildServer(withJournal: true);
            $server->stop();
            $this->workerLeaves($server, $this->regularKey());
            $server->advance();

            $queued = Hilos::$sr->getNextQueuedSignal();
            $this->assertNotNull($queued);
            $this->assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $queued->signalName->getName());
            $this->assertInstanceOf(AgentSignalData::class, $queued->data);
            $batch = $queued->data->data;
            $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $batch);
            $types = array_map(static fn(string $line): string => (string)json_decode($line, true)['t'], $batch->lines);
            $this->assertSame([
                AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
                AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
                AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE,
                AnalyticsJournalRecord::TYPE_WS_CONNECTION_CLOSE,
                AnalyticsJournalRecord::TYPE_WS_RUN_END,
            ], $types);
            $this->assertSame(['sigterm:' . self::PLAIN_WORKER], StopWavesTestLog::$events);

            $server->advance();
            $this->assertContains('agent_stop:' . HilosAgentType::HILOS_ANALYTICS_JOURNAL, StopWavesTestLog::$events);
        } finally {
            Hilos::$ac = $previousCollector;
            Hilos::$sr = $previousRouter;
        }
    }

    /**
     * A worker that has exited may still have its last batch in its socket: the master reads a
     * connection a buffer at a time. The second wave waits for the connection, not the process.
     */
    public function testTheSecondWaveWaitsForTheFirstWavesConnectionsToClose(): void
    {
        $server = $this->buildServer(withJournal: true);
        $connection = new ReflectionClass(StopWavesTestWorkerClient::class)->newInstanceWithoutConstructor();
        $connection->setWorkerIndex(self::PLAIN_WORKER);
        new ReflectionMethod(WorkerServer::class, 'addClient')->invoke($server, $connection);

        $server->stop();
        $this->workerLeaves($server, $this->regularKey());
        $server->advance();
        $server->advance();
        $server->advance();
        $this->assertSame(['sigterm:' . self::PLAIN_WORKER], StopWavesTestLog::$events);

        new ReflectionMethod(AbstractServer::class, 'removeClient')->invoke($server, $connection);
        $server->advance();
        $server->advance();
        $server->advance();
        $this->assertSame([
            'sigterm:' . self::PLAIN_WORKER,
            'agent_stop:' . HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            'sigterm:' . self::JOURNAL_WORKER,
        ], StopWavesTestLog::$events);
    }

    /**
     * Several master passes may go by while the held worker drains its connection before agent_stop.
     */
    public function testTheHeldWorkerGetsItsSigtermOnlyOnceItReportedItsAgentStopped(): void
    {
        $server = $this->buildServer(withJournal: true);
        $connection = $this->connectJournalWorker($server);

        $this->assertFalse($connection->awaitsStopReport(HilosAgentType::HILOS_ANALYTICS_JOURNAL));
        $server->stop();
        $connection->sendAgentStop(HilosAgentType::HILOS_ANALYTICS_JOURNAL);
        $this->workerLeaves($server, $this->regularKey());
        for ($pass = 0; $pass < 5; $pass++) {
            $server->advance();
        }

        $this->assertTrue($connection->awaitsStopReport(HilosAgentType::HILOS_ANALYTICS_JOURNAL));
        $this->assertSame([
            'sigterm:' . self::PLAIN_WORKER,
            'agent_stop:' . HilosAgentType::HILOS_ANALYTICS_JOURNAL,
        ], StopWavesTestLog::$events);

        $connection->reportAgentStopped(HilosAgentType::HILOS_ANALYTICS_JOURNAL);
        $this->assertFalse($connection->awaitsStopReport(HilosAgentType::HILOS_ANALYTICS_JOURNAL));
        $server->advance();
        $this->assertSame([
            'sigterm:' . self::PLAIN_WORKER,
            'agent_stop:' . HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            'sigterm:' . self::JOURNAL_WORKER,
        ], StopWavesTestLog::$events);
    }

    /**
     * A held worker whose connection is gone cannot report the stop; it no longer holds the wave.
     */
    public function testTheHeldWorkerDoesNotWaitForAReportFromALostConnection(): void
    {
        $server = $this->buildServer(withJournal: true);
        $connection = $this->connectJournalWorker($server);

        $server->stop();
        $connection->sendAgentStop(HilosAgentType::HILOS_ANALYTICS_JOURNAL);
        $this->workerLeaves($server, $this->regularKey());
        $server->advance();
        $server->advance();
        $server->advance();
        $this->assertSame([
            'sigterm:' . self::PLAIN_WORKER,
            'agent_stop:' . HilosAgentType::HILOS_ANALYTICS_JOURNAL,
        ], StopWavesTestLog::$events);

        new ReflectionMethod(AbstractServer::class, 'removeClient')->invoke($server, $connection);
        $server->advance();
        $this->assertSame([
            'sigterm:' . self::PLAIN_WORKER,
            'agent_stop:' . HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            'sigterm:' . self::JOURNAL_WORKER,
        ], StopWavesTestLog::$events);
    }

    public function testShutdownWaitsForTheLastLinkedWorkerConnectionAfterProcessesExit(): void
    {
        $server = $this->buildServer(withJournal: false);
        $connection = new ReflectionClass(StopWavesTestWorkerClient::class)->newInstanceWithoutConstructor();
        $connection->setWorkerIndex(self::PLAIN_WORKER);
        new ReflectionMethod(WorkerServer::class, 'addClient')->invoke($server, $connection);
        new ReflectionProperty(WorkerServer::class, 'workers')->setValue($server, []);

        $this->assertFalse($server->isReadyToShutdown());

        new ReflectionMethod(AbstractServer::class, 'removeClient')->invoke($server, $connection);
        $this->assertTrue($server->isReadyToShutdown());
    }

    public function testWithoutAHeldAgentTheStopIsOneWaveAsItWas(): void
    {
        $server = $this->buildServer(withJournal: false);

        $server->stop();
        $server->advance();
        $server->advance();

        $this->assertSame(['sigterm:' . self::PLAIN_WORKER, 'sigterm:' . self::JOURNAL_WORKER], StopWavesTestLog::$events);
    }

    /**
     * @param bool $withJournal Whether the monopolistic worker hosts the journal agent or a plain one
     * @return StopWavesTestWorkerServer Server with a regular and a monopolistic worker, one agent on each
     */
    private function buildServer(bool $withJournal): StopWavesTestWorkerServer
    {
        // Skip the constructor: it reads worker env and creates a log directory this test does not exercise.
        $server = new ReflectionClass(StopWavesTestWorkerServer::class)->newInstanceWithoutConstructor();

        $agents = new StopWavesTestAgentManagerDaemon();
        $agents->addAgent('plain_agent', new StopWavesTestAgentDaemon(false), self::PLAIN_WORKER, false);
        $agents->addAgent(HilosAgentType::HILOS_ANALYTICS_JOURNAL, new StopWavesTestAgentDaemon($withJournal), self::JOURNAL_WORKER, true);
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($server, $agents);

        new ReflectionProperty(WorkerServer::class, 'workers')->setValue($server, [
            $this->regularKey() => $this->worker(WorkerConstants::TYPE_REGULAR, self::PLAIN_WORKER),
            WorkerConstants::TYPE_MONOPOLISTIC . WorkerConstants::KEY_SEPARATOR . self::JOURNAL_WORKER
                => $this->worker(WorkerConstants::TYPE_MONOPOLISTIC, self::JOURNAL_WORKER),
        ]);

        return $server;
    }

    /**
     * @param StopWavesTestWorkerServer $server Server receiving the journal worker's reports
     * @return StopWavesTestWorkerClient Connection of the held monopolistic worker
     */
    private function connectJournalWorker(StopWavesTestWorkerServer $server): StopWavesTestWorkerClient
    {
        $connection = new ReflectionClass(StopWavesTestWorkerClient::class)->newInstanceWithoutConstructor();
        $connection->setWorkerIndex(self::JOURNAL_WORKER);
        $connection->setIsMonopolistic(true);
        new ReflectionProperty(WorkerClient::class, 'isRegistered')->setValue($connection, true);
        new ReflectionProperty(WorkerClient::class, 'agentManager')->setValue(
            $connection,
            new ReflectionProperty(WorkerServer::class, 'agentManager')->getValue($server),
        );
        new ReflectionProperty(WorkerClient::class, 'workerServer')->setValue($connection, $server);
        new ReflectionMethod(WorkerServer::class, 'addClient')->invoke($server, $connection);

        return $connection;
    }

    /**
     * @param string $type Worker type
     * @param int $index Worker index
     * @return array<string, Process|string|int> Worker record as the server keeps it
     */
    private function worker(string $type, int $index): array
    {
        $process = new ReflectionClass(StopWavesTestProcess::class)->newInstanceWithoutConstructor();
        $process->index = $index;

        return [
            WorkerConstants::FIELD_WORKER_PROCESS => $process,
            WorkerConstants::FIELD_WORKER_TYPE => $type,
            WorkerConstants::FIELD_WORKER_INDEX => $index,
        ];
    }

    /**
     * @return string Key of the regular worker
     */
    private function regularKey(): string
    {
        return WorkerConstants::TYPE_REGULAR . WorkerConstants::KEY_SEPARATOR . self::PLAIN_WORKER;
    }

    /**
     * @param WorkerServer $server Server whose worker exited
     * @param string $key Key of the worker that exited
     */
    private function workerLeaves(WorkerServer $server, string $key): void
    {
        $workers = new ReflectionProperty(WorkerServer::class, 'workers');
        $remaining = $workers->getValue($server);
        unset($remaining[$key]);
        $workers->setValue($server, $remaining);
        $first = new ReflectionProperty(WorkerServer::class, 'firstStopProcesses');
        $first->setValue($server, []);
    }
}

/**
 * What the server did, in order.
 */
final class StopWavesTestLog
{
    /** @var list<string> */
    public static array $events = [];
}

/**
 * Worker server that records the agent stops it sends and lets the test drive the second wave.
 */
final class StopWavesTestWorkerServer extends WorkerServer
{
    /** One explicit fixture dispatch completion precedes the next isolated wave step. */
    public function advance(): void
    {
        $barrier = $this->pendingStopDispatch();
        if ($barrier !== null) {
            $this->completeStopDispatch($barrier);
        }
        $this->advanceSecondStopWave();
    }

    /**
     * @param string $agentType Fixture input
     * @param ?string $agentIndex Fixture input
     * @param ?AgentStartSink $immediateStartSink Synchronous notification port for this call
     * @param bool $keepPageMirrors Restart disposition, unused by this shutdown fixture
     */
    protected function stopAgent(
        string $agentType, ?string $agentIndex = null, ?AgentStartSink $immediateStartSink = null, bool $keepPageMirrors = false,
    ): void {
        StopWavesTestLog::$events[] = 'agent_stop:' . $agentType;
    }

    protected function onStart(): void
    {
        // Not used in this test
    }
}

/**
 * Worker client whose stop reports are fed through the ordinary frame parser.
 */
final class StopWavesTestWorkerClient extends WorkerClient
{
    public function __construct()
    {
    }

    /**
     * @param string $agentId Agent reported stopped by the worker
     * @throws InvalidFormatException When the frame cannot be decoded
     * @throws InvalidArgumentException When handling a frame cannot name a queued signal
     * @throws AgentDaemonCreationFailedException When handling a frame cannot create an agent
     */
    public function reportAgentStopped(string $agentId): void
    {
        $this->readBuffer .= new WorkerAgentStoppedDTO($agentId)->toJson() . "\n";
        $this->processReadBuffer();
    }
}

/**
 * Process that records its SIGTERM instead of sending one.
 */
final class StopWavesTestProcess extends Process
{
    public int $index = 0;

    public function stop(?float $shutdownTimeout = null): void
    {
        StopWavesTestLog::$events[] = 'sigterm:' . $this->index;
    }
}

/**
 * Agent manager whose factory is never asked.
 */
final class StopWavesTestAgentManagerDaemon extends AgentManagerDaemon
{
    /**
     * @param string $agentType Agent type that was asked for
     * @param ?string $agentIndex Agent index that was asked for
     * @return AgentDaemonInterface A plain daemon
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        return new StopWavesTestAgentDaemon(false);
    }
}

/**
 * Agent daemon that stops after the other workers, or does not.
 */
final class StopWavesTestAgentDaemon extends AbstractAgentDaemon
{
    public function __construct(private readonly bool $stopsLast)
    {
    }

    public function requiresMonopolisticProcess(): bool
    {
        return $this->stopsLast;
    }

    public function stopsAfterOtherWorkers(): bool
    {
        return $this->stopsLast;
    }

    /**
     * @param AgentMessageDTOInterface $message Message that would go to a user; unused here
     */
    public function sendToUser(AgentMessageDTOInterface $message): void
    {
        // Not used in this test
    }
}
