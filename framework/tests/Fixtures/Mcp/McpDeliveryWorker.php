<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Closure;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\TopologyAgentFactory;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Process;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Assert;
use ReflectionMethod;

/**
 * Worker of the project bound now, with its agents running and lists of lines in place of the socket.
 *
 * The lines are the ones the socket carries: {@see receive()} takes what the master writes and returns what
 * the worker answers, and {@see masterFrame()} does the master's part between two workers.
 */
final class McpDeliveryWorker extends WorkerManager
{
    /** The moment the clock of every such worker shows, in Unix epoch milliseconds */
    private const int NOW_MS = 1_000;

    /** @var list<string> Lines written to the master and not taken yet */
    private array $written = [];

    /** @param string ...$agentTypes Agents that run in this worker */
    public function __construct(string ...$agentTypes)
    {
        parent::__construct(1);
        $this->daemonClient = new class (function (string $line): void {
            $this->written[] = $line;
        }) extends WorkerDaemonClient {
            /** @param Closure(string): void $write Takes each complete line */
            public function __construct(private readonly Closure $write)
            {
            }

            /** @return bool True: the lines always have somewhere to go */
            public function isConnected(): bool
            {
                return true;
            }

            /** @param string $line Complete line for the master */
            public function sendEncodedLine(string $line): void
            {
                ($this->write)($line);
            }
        };
        foreach ($agentTypes as $agentType) {
            $this->agentManager->createAndAddAgent($agentType, null);
        }
    }

    /**
     * Starts a worker of {@see McpDeliveryFixtureHilos} in a PHP process of its own, served by {@see serve()}.
     *
     * A second process is needed because the subject never leaves one: whether the executor depends on the
     * indexes and the send counter of the process the call came from. A stand cannot show it, as no public
     * address calls an operation yet, and no external service is missing for a stand gateway to stand in for.
     *
     * @param string $logFile Journal of the process, as its output carries the answers
     * @param string ...$agentTypes Agents that run there
     * @return Process Started process; whoever started it stops it
     */
    public static function start(string $logFile, string ...$agentTypes): Process
    {
        return new Process(PHP_BINARY, [
            '-r',
            'require $argv[1]; ' . self::class . '::serve(...array_slice($argv, 2));',
            '--',
            dirname(__DIR__, 4) . '/vendor/autoload.php',
            $logFile,
            ...$agentTypes,
        ]);
    }

    /**
     * Body of the separate process: answers each line of its input until the input ends.
     *
     * @param string $logFile Journal of the process
     * @param string ...$agentTypes Agents that run in it
     */
    public static function serve(string $logFile, string ...$agentTypes): void
    {
        Logger::setLogFile($logFile);
        McpDeliveryFixtureHilos::initBrowser();
        $worker = new self(...$agentTypes);
        while (($line = fgets(STDIN)) !== false) {
            fwrite(STDOUT, implode('', $worker->receive($line)));
        }
    }

    /**
     * Restores a line a worker wrote, routes its signal and addresses it to the only recipient.
     *
     * @param string $line Agent signal written by a worker
     * @param int $deliveryId Number under which the receiving worker reports the delivery
     * @return string Line for the worker of the recipient
     */
    public static function masterFrame(string $line, int $deliveryId): string
    {
        $message = WorkerDTO::factoryWorkerDTO($line);
        Assert::assertInstanceOf(WorkerAgentMessageDTO::class, $message);
        $destinations = new TestProjectSignalRouter(Hilos::appClass())->getDestinations($message->signal);
        Assert::assertCount(1, $destinations);
        Assert::assertInstanceOf(AgentDestination::class, $destinations[0]);

        return WorkerDaemonClient::encodeLine(new DaemonAgentMessageDTO(
            $destinations[0]->agentType,
            $message->signal,
            deliveryId: $deliveryId,
            deadlineAtMs: self::NOW_MS + 1,
        ));
    }

    /** @param AgentInterface $agent Agent to run, in place of the running one of its type */
    public function place(AgentInterface $agent): void
    {
        $this->agentManager->addAgent($agent->getId(), $agent);
    }

    /**
     * @param string $agentType Type of a running agent
     * @return AgentInterface That agent
     */
    public function agent(string $agentType): AgentInterface
    {
        return $this->agentManager->getAgent($agentType);
    }

    /**
     * @param string $line Line written by the master
     * @return list<string> Lines the worker answered with
     */
    public function receive(string $line): array
    {
        $this->handleDaemonMessage(WorkerDTO::factoryWorkerDTO($line));

        return $this->flush();
    }

    /** @return list<string> Lines of everything queued since the last call */
    public function flush(): array
    {
        new ReflectionMethod(WorkerManager::class, 'dispatchSignals')->invoke($this);
        $written = $this->written;
        $this->written = [];

        return $written;
    }

    /** @return int The fixed moment */
    protected function agentSignalTimeMs(): int
    {
        return self::NOW_MS;
    }

    /** @return SignalRouter Router over the project bound now */
    protected function createSignalRouter(): SignalRouter
    {
        return new TestProjectSignalRouter(Hilos::appClass());
    }

    /** @return AgentManager Manager that builds the agents of the project bound now */
    protected function createAgentManager(): AgentManager
    {
        return new class extends AgentManager {
            /**
             * @param string $agentType Type from the project's registry
             * @param ?string $agentIndex Index of an indexed agent
             * @return AgentInterface Its worker side
             */
            protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
            {
                return TopologyAgentFactory::createWorker(Hilos::appClass(), $agentType, $agentIndex);
            }
        };
    }
}
