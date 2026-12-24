<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Hilos;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\State\Collection\HilosProbeFleetStatuses;
use Hilos\Runtime\State\Item\HilosProbeFleetStatus;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class WorkerManagerAgentOrderTest extends TestCase
{
    private ?SignalRouter $previousRouter;

    /** @var list<WorkerDTO> Frames the worker wrote, decoded as on the master */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
    }

    protected function tearDown(): void
    {
        ExecutionContext::clear();
        SourceInterestRegistry::readsWhatItMounts();
        Hilos::$sr = $this->previousRouter;

        parent::tearDown();
    }

    public function testStopOfAnAbsentAgentReportsThatItIsStopped(): void
    {
        $agent = new WorkerManagerAgentOrderTestAgent();
        $worker = new AgentOrderTestWorker($agent, $this->client());

        $worker->handleDaemonMessage(new AgentStopDTO($agent->getId(), stopId: 7));

        self::assertEquals([WorkerAgentStoppedDTO::forOrder($agent->getId(), 7)], $this->sent);
        self::assertSame(0, $agent->stops);
    }

    public function testSelfStopReportPrecedesARequestedKeepWaitingOnTheSameRtDebt(): void
    {
        $agent = new WorkerManagerAgentOrderTestAgent();
        $worker = new AgentOrderTestWorker($agent, $this->client());
        $worker->handleDaemonMessage(new AgentStartDTO($agent->getId()));
        $this->sent = [];

        $states = HilosProbeFleetStatuses::init();
        $first = HilosProbeFleetStatus::create('first');
        $second = HilosProbeFleetStatus::create('second');
        $states->add($first);
        $states->add($second);
        $room = false;
        RtOrdinaryAdmission::consumeBy(static function () use (&$room): bool { return $room; });
        RtTruthSourceRegistry::register(HilosProbeFleetStatus::RT_COLLECTION, TruthSourceKeys::all(), $agent->getId());
        try {
            $agent->duringStop = static function () use ($states, $first, $second): void {
                RtOrdinaryAdmission::bindSourceQueue(new RtOrdinaryQueue(RtRowArena::process(), maxCleanupOperations: 1));
                RtOrdinaryAdmission::removeAsCleanup($states, HilosProbeFleetStatus::RT_COLLECTION, $first);
                RtOrdinaryAdmission::removeAsCleanup($states, HilosProbeFleetStatus::RT_COLLECTION, $second);
            };
            $agent->requestStop();
            (new ReflectionMethod(WorkerManager::class, 'tickAgents'))->invoke($worker);
            self::assertSame(1, $agent->stops);
            self::assertNull($states->get($first->getId()));
            self::assertSame($second, $states->get($second->getId()));
            self::assertTrue(RtOrdinaryAdmission::owes($agent->getId()));
            self::assertSame([HilosProbeFleetStatus::RT_COLLECTION], RtTruthSourceRegistry::collectionsOf($agent->getId()));

            $keep = new AgentStopDTO($agent->getId(), AgentStopDTO::KEEP_RESTART_MIRRORS, 7);
            $worker->handleDaemonMessage($keep);
            $worker->handleDaemonMessage($keep);
            $worker->handleDaemonMessage(new AgentStopDTO($agent->getId(), stopId: 8));
            self::assertSame([], $this->sent);
            self::assertSame(1, $agent->stops);

            ExecutionContext::clear();
            $room = true;
            RtOrdinaryAdmission::handOnCommitted();
            self::assertFalse(RtOrdinaryAdmission::owes($agent->getId()));
            self::assertNull($states->get($second->getId()));
            $reportPaidStops = new ReflectionMethod(WorkerManager::class, 'reportStopsPaidUp');
            $reportPaidStops->invoke($worker);
            $reportPaidStops->invoke($worker);
            self::assertSame([], RtTruthSourceRegistry::collectionsOf($agent->getId()));
            self::assertEquals([
                new WorkerRtSourceReleasedDTO($agent->getId()),
                new WorkerAgentStoppedDTO($agent->getId()),
                WorkerAgentStoppedDTO::forOrder($agent->getId(), 7),
                WorkerAgentStoppedDTO::forOrder($agent->getId(), 8),
            ], $this->sent);
        } finally {
            RtTruthSourceRegistry::unregisterAgent($agent->getId());
            RtOrdinaryAdmission::reset();
        }
    }

    public function testDiscardingRestartMirrorsAndAnEmptyStopOrderSendNoReport(): void
    {
        $agent = new WorkerManagerAgentOrderTestAgent();
        $worker = new AgentOrderTestWorker($agent, $this->client());

        $worker->handleDaemonMessage(new AgentStopDTO($agent->getId(), AgentStopDTO::DISCARD_RESTART_MIRRORS));
        $worker->handleDaemonMessage(new AgentStopDTO(''));

        self::assertSame([], $this->sent);
    }

    public function testDuplicateStartReportsOnlyAnInstanceThatFinishedStarting(): void
    {
        $agent = new WorkerManagerAgentOrderTestAgent();
        $worker = new AgentOrderTestWorker($agent, $this->client());
        $order = new AgentStartDTO($agent->getId());
        $reportsDuringStart = null;
        $agent->duringStart = function () use ($worker, $order, &$reportsDuringStart): void {
            $worker->handleDaemonMessage($order);
            $reportsDuringStart = $this->reports();
        };

        $worker->handleDaemonMessage($order);
        $report = new WorkerAgentStartedDTO($agent->getId(), $agent->getType(), $agent->getIndex());
        self::assertSame([], $reportsDuringStart);
        self::assertEquals([$report], $this->reports());

        $worker->handleDaemonMessage($order);

        self::assertEquals([$report, $report], $this->reports());
        self::assertSame(1, $agent->starts);
    }

    public function testAnInterruptedStartTailEndsTheWorkerLinkWithoutReportingSuccess(): void
    {
        $orders = [
            new AgentStartDTO(WorkerManagerAgentOrderTestAgent::AGENT_TYPE),
            new AgentStartDTO(WorkerManagerAgentOrderTestAgent::AGENT_TYPE),
        ];
        $failure = new RuntimeException('Start could not report its source interest');
        $client = $this->client(function (WorkerDTO $frame) use ($failure): void {
            if ($frame instanceof WorkerSourceInterestDTO && $this->sent === []) {
                throw $failure;
            }
        });
        $client->method('getNextMessage')->willReturnCallback(static function () use (&$orders): ?WorkerDTO {
            return array_shift($orders);
        });
        $client->expects(self::once())->method('close');
        $agent = new WorkerManagerAgentOrderTestAgent();
        $worker = new AgentOrderTestWorker($agent, $client);

        $worker->run();

        self::assertCount(1, $orders);
        self::assertSame(0, $worker->ticks);
        self::assertSame(1, $agent->starts);
        self::assertSame(1, $agent->stops);
        self::assertSame([], $this->reports());
        self::assertCount(1, $worker->failures);
        self::assertSame($failure, $worker->failures[0]->failure);
    }

    /**
     * @param ?Closure(WorkerDTO): void $beforeSend Callback simulating a failure while publishing the start
     * @return WorkerDaemonClient&MockObject Worker link capturing outgoing frames
     */
    private function client(?Closure $beforeSend = null): WorkerDaemonClient
    {
        $client = $this->createMock(WorkerDaemonClient::class);
        $client->method('isConnected')->willReturn(true);
        $client->method('send')->willReturnCallback(function (WorkerDTO|array $frame) use ($beforeSend): void {
            $dto = is_array($frame) ? WorkerDTO::factoryWorkerDTO(json_encode($frame, JSON_THROW_ON_ERROR)) : $frame;
            $beforeSend?->__invoke($dto);
            $this->sent[] = $dto;
        });

        return $client;
    }

    /** @return list<WorkerDTO> Lifecycle facts from the worker */
    private function reports(): array
    {
        return array_values(array_filter($this->sent, static fn(WorkerDTO $frame): bool =>
            $frame instanceof WorkerAgentStartedDTO || $frame instanceof WorkerAgentStartFailedDTO || $frame instanceof WorkerAgentStoppedDTO));
    }
}

final class WorkerManagerAgentOrderTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'unit_agent_order';

    /** @var ?Closure(): void Work to run during the start hook */
    public ?Closure $duringStart = null;

    /** @var ?Closure(): void Work to run during the stop hook */
    public ?Closure $duringStop = null;

    public int $starts = 0;
    public int $stops = 0;

    public function onStart(): void
    {
        $this->starts++;
        ($this->duringStart)?->__invoke();
    }

    public function onStop(): void
    {
        $this->stops++;
        ($this->duringStop)?->__invoke();
    }

    /** Requests the usual stop at the end of the next agent tick. */
    public function requestStop(): void
    {
        $this->selfStop();
    }
}

final class AgentOrderTestWorker extends WorkerManager
{
    /** @var list<ContainedFailure> Failures seen by the worker's project hook */
    public array $failures = [];

    public int $ticks = 0;

    /**
     * @param AgentInterface $agent Agent supplied by the worker's factory
     * @param WorkerDaemonClient $client In-memory link standing in for the daemon
     */
    public function __construct(private readonly AgentInterface $agent, WorkerDaemonClient $client)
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
            public function __construct(private readonly AgentInterface $agent)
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
    }

    protected function setupErrorHandling(): void
    {
    }

    protected function setupSignalHandlers(): void
    {
    }

    protected function onTick(): void
    {
        $this->ticks++;
        $this->shouldExit = true;
    }

    protected function onTickFailure(ContainedFailure $failure): void
    {
        $this->failures[] = $failure;
    }
}
