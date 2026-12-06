<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Core\Agent;

use Closure;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Agent\SentSignalDoneListener;
use Hilos\Core\Agent\SentSignalOutcome;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDelivery;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\UnconfirmedSignalData;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusal;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DaemonConnectionState;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Utils\Logger;
use Hilos\Utils\LogLevel;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Socket;

final class SentSignalOutcomeTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private ?string $previousAgent;
    private ?string $previousLogFile;
    private LogLevel $previousLevel;
    private WorkerManager $worker;
    private OutcomeTestIpc $workerIpc;
    private OutcomeTestIpc $masterIpc;

    /** @var list<WorkerAgentMessageDTO> Agent signals written to the worker IPC */
    private array $sent = [];

    protected function setUp(): void
    {
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        self::assertTrue(socket_set_nonblock($sockets[0]));
        self::assertTrue(socket_set_nonblock($sockets[1]));
        $this->workerIpc = new OutcomeTestIpc($sockets[0]);
        $this->masterIpc = new OutcomeTestIpc($sockets[1]);
        $this->previousRouter = Hilos::$sr;
        $this->previousAgent = ExecutionContext::currentAgentId();
        $this->previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $this->previousLevel = Logger::writeLevel();
        Logger::resetLogFile();
        Logger::setWriteLevel(LogLevel::Warning);
        ob_start();
    }

    protected function tearDown(): void
    {
        $this->workerIpc->close();
        $this->masterIpc->close();
        ob_end_clean();
        if ($this->previousLogFile !== null) {
            Logger::setLogFile($this->previousLogFile);
        }
        Logger::setWriteLevel($this->previousLevel);
        Hilos::$sr = $this->previousRouter;
        ExecutionContext::setCurrentAgentId($this->previousAgent);
        parent::tearDown();
    }

    public function testThePageAndAgentReturnTheirWireNumbersAndConsumeOnlyConfirmedSends(): void
    {
        $agent = new OutcomeTestListener();
        $this->start($agent);
        $page = new class ($agent) extends AbstractPage {
            /** @return int Number returned to the calling page */
            public function publish(): int
            {
                return $this->sendToAgent('page', new SignalData());
            }
        };
        $pageId = $page->publish();
        $progressId = $agent->sendToAgent('progress', new OutcomeTestProgress());
        Hilos::$sr->queueSignalEnvelope(new SignalDTO(
            $agent->getAgentSignalSource(), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('direct'), new AgentSignalData(new SignalData()),
        ));
        $this->dispatch();
        self::assertSame([1, 2, 3], [$agent->startId, $pageId, $progressId]);
        self::assertSame([1, 2, 3, 4], array_column($this->sent, 'sendId'));
        self::assertSame([true, true, false, true], array_column($this->sent, 'reportDone'));
        self::assertSame([$agent->startId, $pageId, 4], $this->pending($agent));

        // A repeated start leaves both the first admissible number and the exact outstanding set intact.
        $this->worker->handleDaemonMessage(new AgentStartDTO($agent->getId()));
        $this->report($pageId, DeliveryOutcome::Done, name: 'page');
        $this->report($pageId, DeliveryOutcome::Done, name: 'page');
        $this->report($agent->startId, DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::Busy, 1700000000123));
        $this->report(4, DeliveryOutcome::Done, name: 'direct');
        self::assertSame([$pageId, $agent->startId, 4], array_column($agent->heard, 'sendId'));
        self::assertSame(['page', 'start', 'direct'], array_column($agent->heard, 'signalName'));
        self::assertSame(DeliveryRefusalReason::Busy, $agent->heard[1]->refusal->reason);
        self::assertSame(1700000000123, $agent->heard[1]->refusal->until);
        self::assertSame('receiver', $agent->heard[1]->addressee);
        self::assertSame([], $this->pending($agent));
    }

    public function testADirectUnconfirmedEnvelopeKeepsItsDeclarationThroughWorkerIpc(): void
    {
        $agent = new OutcomeTestListener();
        $this->start($agent);
        Hilos::$sr->queueSignalEnvelope(new SignalDTO(
            $agent->getAgentSignalSource(), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('progress'), new AgentSignalData(new OutcomeTestProgress(), 31), ['userActionKey' => 'refresh'],
        ));
        $this->dispatch();
        self::assertSame([$agent->startId], $this->pending($agent));
        $frame = $this->sent[1];
        self::assertSame(2, $frame->sendId);
        self::assertArrayNotHasKey('reportDone', $frame->toArray());
        self::assertSame(SignalDelivery::Unconfirmed, SignalDelivery::of($frame->signal));

        // This master has no concrete class for the worker's progress payload.
        $wire = $frame->toArray();
        unset($wire['signal']['data']['dataType']);
        $decoded = WorkerAgentMessageDTO::fromArray($wire);
        self::assertSame(SignalData::class, $decoded->signal->data->data::class);
        Hilos::$sr = new SignalRouter();
        $roster = $this->getMockBuilder(AgentManagerDaemon::class)->onlyMethods(['createAgentDaemon'])->getMock();
        $roster->handleAgentMessage($decoded);
        $queued = Hilos::$sr->getNextQueuedSignal();
        self::assertSame('refresh', $queued->meta['userActionKey']);
        self::assertSame(SignalDelivery::Unconfirmed, SignalDelivery::of($queued));
        self::assertSame(31, $queued->data->receiptId);
        self::assertSame(2, $queued->localSend->sendId);
        self::assertFalse($queued->localSend->reportDone);

        // A newer receiver can know the class even when the sending worker declared its send confirmed.
        $wire = $frame->toArray();
        unset($wire['signal']['meta'][SignalDelivery::META_KEY]);
        $roster->handleAgentMessage(WorkerAgentMessageDTO::fromArray($wire));
        $confirmed = Hilos::$sr->getNextQueuedSignal();
        self::assertInstanceOf(OutcomeTestProgress::class, $confirmed->data->data);
        self::assertSame(SignalDelivery::Confirmed, SignalDelivery::of($confirmed));
    }

    /** @param bool $throws Whether the payload fails while computing its array */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testALocalPackingFailureLeavesTheNextSendOnTheSameIpc(bool $throws): void
    {
        $agent = new OutcomeTestListener();
        $this->start($agent);
        $estimate = ['value' => sqrt(-1)];
        $payload = $throws ? new class extends SignalData {
            /** @return array<string, mixed> Computed estimate */
            public function toArray(): array
            {
                throw new RuntimeException('Estimate is unavailable');
            }
        } : new SignalData($estimate);
        $bad = $agent->sendToAgent('estimate', $payload);
        $progress = $this->createStub(UnconfirmedSignalData::class);
        $progress->method('toArray')->willReturnCallback($payload->toArray(...));
        $agent->sendToAgent('progress', $progress);
        Hilos::$sr->queueSignal(new SignalSource(SignalSource::WORKER), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('worker-estimate'), new AgentSignalData($payload));
        $good = $agent->sendToAgent('estimate', new SignalData(['value' => sqrt(9)]));
        self::assertSame([], $agent->heard);
        new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($this->worker);
        $this->readSends();
        self::assertSame([], $agent->heard);
        self::assertSame([$agent->startId, $good], array_column($this->sent, 'sendId'));
        $log = (string)ob_get_contents();
        self::assertStringContainsString('Signal worker-estimate: JSON encoding failed', $log);
        self::assertStringNotContainsString('Signal progress', $log);
        self::assertEquals(['value' => 3], $this->sent[1]->signal->data->data->toArray());
        $this->dispatch();
        self::assertSame([$bad], array_column($agent->heard, 'sendId'));
        self::assertSame([$agent->startId, $good], $this->pending($agent));
        self::assertNull($agent->heard[0]->refusal);
        $this->report($good, DeliveryOutcome::Done, name: 'estimate');
        self::assertSame([$bad, $good], array_column($agent->heard, 'sendId'));
        self::assertSame([DeliveryOutcome::NotDelivered, DeliveryOutcome::Done], array_column($agent->heard, 'outcome'));
        self::assertSame([$agent->getId(), $agent->getId()], $agent->contexts);
        self::assertSame([$agent->startId], $this->pending($agent));
    }

    public function testTheSenderWithoutASuccessListenerKeepsOnlyTheRegistrationBoundary(): void
    {
        $agent = new OutcomeTestAgent();
        $this->start($agent);
        for ($i = 0; $i < 100; ++$i) {
            $agent->sendToAgent('save', new SignalData());
        }
        $this->dispatch();
        self::assertCount(101, $this->sent);
        self::assertNotContains(true, array_column($this->sent, 'reportDone'));
        self::assertSame([], $this->pending($agent));
        $this->worker->handleDaemonMessage(new AgentStartDTO($agent->getId()));
        $this->report($agent->startId, DeliveryOutcome::Expired);
        $this->report(2, DeliveryOutcome::Unknown, name: 'save');
        $this->report(3, DeliveryOutcome::NotDelivered, name: 'save');
        self::assertSame([DeliveryOutcome::Expired, DeliveryOutcome::Unknown, DeliveryOutcome::NotDelivered], array_column($agent->heard, 'outcome'));
        self::assertSame([$agent->getId(), $agent->getId(), $agent->getId()], $agent->contexts);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testReplacementDoesNotReceiveTheOldRemoteOrLocalFailure(bool $oldListens): void
    {
        $old = $oldListens ? new OutcomeTestListener() : new OutcomeTestAgent();
        $next = $oldListens ? new OutcomeTestAgent() : new OutcomeTestListener();
        $this->start($old, $next);
        $old->sendToAgent('photo', new SignalData(['text' => str_repeat('a', SocketConstants::MAX_AGENT_SIGNAL_BYTES)]));
        $old->stopFails = true;
        $this->worker->handleDaemonMessage(new AgentStopDTO($old->getId()));
        self::assertSame([], $this->pending($old));
        $this->worker->handleDaemonMessage(new AgentStartDTO($next->getId()));
        $this->dispatch();
        self::assertSame([$oldListens, !$oldListens], array_column($this->sent, 'reportDone'));
        $this->report($old->startId, DeliveryOutcome::Unknown);
        $this->report($next->startId, DeliveryOutcome::Expired);
        self::assertSame([], $old->heard);
        self::assertSame([$next->startId], array_column($next->heard, 'sendId'));
        $log = (string)ob_get_contents();
        $prefix = preg_quote(Logger::AGENT_LOG_MARKER . $old->getId() . '|WARNING|', '/');
        self::assertMatchesRegularExpression('/' . $prefix . '[^\n]*Signal start to receiver: unknown/', $log);
        self::assertMatchesRegularExpression('/' . $prefix . '[^\n]*Signal photo refused: too_large/', $log);
    }

    public function testLocalSizeRefusalRunsAfterTheSenderAndCanQueueTheNextSend(): void
    {
        $agent = new OutcomeTestListener();
        $id = null;
        $agent->duringStart = function () use ($agent, &$id): void {
            $text = ['text' => str_repeat('a', SocketConstants::MAX_AGENT_SIGNAL_BYTES)];
            $id = $agent->sendToAgent('photo', new SignalData($text));
            $agent->sendToAgent('progress', new OutcomeTestProgress($text));
        };
        $agent->afterOutcome = fn () => $agent->sendToAgent('retry', new SignalData());
        $this->start($agent);
        self::assertSame([], $agent->heard);
        $this->dispatch();
        self::assertSame([$id], array_column($agent->heard, 'sendId'));
        self::assertSame(DeliveryRefusalReason::TooLarge, $agent->heard[0]->refusal->reason);
        self::assertNull($agent->heard[0]->addressee);
        self::assertSame([$agent->getId()], $agent->contexts);
        self::assertSame([$agent->startId], array_column($this->sent, 'sendId'));
        $this->dispatch();
        self::assertSame([$agent->startId, 4], array_column($this->sent, 'sendId'));
    }

    public function testTheLocalRefusalCanFinishAfterTheDispatchConnectionCloses(): void
    {
        $agent = new OutcomeTestListener();
        $this->start($agent);
        $id = $agent->sendToAgent('photo', new SignalData(['text' => str_repeat('a', SocketConstants::MAX_AGENT_SIGNAL_BYTES)]));
        new ReflectionMethod(WorkerManager::class, 'dispatchQueuedSignalsToDaemon')->invoke($this->worker);
        self::assertSame([], $agent->heard);
        new ReflectionProperty(WorkerManager::class, 'daemonClient')->setValue($this->worker, null);
        $this->dispatch();
        self::assertSame([$id], array_column($agent->heard, 'sendId'));
        self::assertSame(DeliveryRefusalReason::TooLarge, $agent->heard[0]->refusal->reason);
    }

    #[TestWith(['done'])]
    #[TestWith(['expired'])]
    public function testAThrowingHookConsumesItsNumberAndLogsTheError(string $value): void
    {
        $agent = new OutcomeTestListener();
        $this->start($agent);
        $agent->afterOutcome = static fn () => throw new RuntimeException('callback interrupted');
        $errorLog = tempnam(sys_get_temp_dir(), 'sent-signal-');
        self::assertIsString($errorLog);
        $errorDestination = new ReflectionProperty(Logger::class, 'errorLogFile');
        $previousErrorLog = $errorDestination->getValue();
        Logger::setErrorLogFile($errorLog);
        try {
            $this->report($agent->startId, DeliveryOutcome::from($value));
            $line = file_get_contents($errorLog);
        } finally {
            $errorDestination->setValue(null, $previousErrorLog);
            unlink($errorLog);
        }
        self::assertSame([], $this->pending($agent));
        self::assertSame([$agent->getId()], $agent->contexts);
        $this->report($agent->startId, DeliveryOutcome::Done);
        self::assertCount(1, $agent->heard);
        $prefix = preg_quote(Logger::AGENT_LOG_MARKER . $agent->getId() . '|ERROR|', '/');
        self::assertIsString($line);
        self::assertMatchesRegularExpression('/' . $prefix . '[^\n]*callback interrupted/', $line);
    }

    public function testTheDefaultFailureHookWritesTheOriginalWarning(): void
    {
        $agent = new class extends OutcomeTestAgent {
            /** @param SentSignalOutcome $outcome Failure written by the default hook */
            protected function onSentSignalFailed(SentSignalOutcome $outcome): void
            {
                AbstractAgent::onSentSignalFailed($outcome);
            }
        };
        $this->start($agent);
        $this->report($agent->startId, DeliveryOutcome::Refused, new DeliveryRefusal(DeliveryRefusalReason::AgentStopped));
        $prefix = preg_quote(Logger::AGENT_LOG_MARKER . $agent->getId() . '|WARNING|', '/');
        self::assertMatchesRegularExpression('/' . $prefix . '[^\n]*Signal start to receiver refused: agent_stopped/', (string)ob_get_contents());
    }

    /** @param OutcomeTestAgent ...$agents Instances constructed in start order */
    private function start(OutcomeTestAgent ...$agents): void
    {
        $roster = $this->getMockBuilder(AgentManager::class)->onlyMethods(['createAgent'])->getMock();
        $roster->method('createAgent')->willReturn(...$agents);
        $this->worker = new class ($roster, $this->workerIpc) extends WorkerManager {
            /**
             * @param AgentManager $roster Factory for the successive instances
             * @param WorkerDaemonClient $client Captures the outgoing IPC
             */
            public function __construct(private readonly AgentManager $roster, WorkerDaemonClient $client)
            {
                parent::__construct(1);
                $this->daemonClient = $client;
            }

            /** @return AgentManager Roster serving the real worker start and stop paths */
            protected function createAgentManager(): AgentManager
            {
                return $this->roster;
            }

            /** @return SignalRouter Fresh process-local queue */
            protected function createSignalRouter(): SignalRouter
            {
                return new SignalRouter();
            }
        };
        $this->worker->handleDaemonMessage(new AgentStartDTO($agents[0]->getId()));
    }

    private function dispatch(): void
    {
        new ReflectionMethod(WorkerManager::class, 'dispatchSignals')->invoke($this->worker);
        $this->readSends();
    }

    private function readSends(): void
    {
        while ($this->workerIpc->hasPendingWrite()) {
            $this->workerIpc->write();
            $this->masterIpc->read();
        }
        while (($frame = $this->masterIpc->getNextMessage()) !== null) {
            if ($frame instanceof WorkerAgentMessageDTO) {
                $this->sent[] = $frame;
            }
        }
    }

    /**
     * @param AbstractAgent $agent Sending instance
     * @return list<int> Sends still owned by this exact instance
     */
    private function pending(AbstractAgent $agent): array
    {
        return array_keys(new ReflectionProperty(AbstractAgent::class, 'pendingSentSignals')->getValue($agent));
    }

    /**
     * @param int $id Number returned when the agent queued the signal
     * @param DeliveryOutcome $outcome Terminal outcome of this send
     * @param ?DeliveryRefusal $refusal Details for refused sends
     * @param string $name Original signal name
     */
    private function report(int $id, DeliveryOutcome $outcome, ?DeliveryRefusal $refusal = null, string $name = 'start'): void
    {
        $this->masterIpc->send(new DaemonAgentSignalOutcomeDTO(OutcomeTestAgent::AGENT_TYPE, $name, 'receiver', $id, $outcome, $refusal));
        $this->masterIpc->write();
        $this->workerIpc->read();
        $frame = $this->workerIpc->getNextMessage();
        self::assertInstanceOf(DaemonAgentSignalOutcomeDTO::class, $frame);
        $this->worker->handleDaemonMessage($frame);
    }
}

/** One end of the fixture's connected, nonblocking worker IPC. */
final class OutcomeTestIpc extends WorkerDaemonClient
{
    /** @param Socket $socket Connected socket of the test pair */
    public function __construct(Socket $socket)
    {
        $this->socket = $socket;
        $this->state = DaemonConnectionState::CONNECTED;
    }
}

class OutcomeTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'outcome_sender';

    public int $startId;
    public bool $stopFails = false;
    public ?Closure $duringStart = null;
    public ?Closure $afterOutcome = null;

    /** @var list<SentSignalOutcome> Outcomes observed in callback order */
    public array $heard = [];

    /** @var list<?string> Active worker context at each callback */
    public array $contexts = [];

    /** Sends before the worker announces this instance's start. */
    public function onStart(): void
    {
        $this->startId = $this->sendToAgent('start', new SignalData());
        $this->duringStart?->__invoke();
    }

    /** A failed stop hook still releases outstanding sends. */
    public function onStop(): void
    {
        if ($this->stopFails) {
            throw new RuntimeException('stop interrupted');
        }
    }

    /** @param SentSignalOutcome $outcome Recorded failure */
    protected function onSentSignalFailed(SentSignalOutcome $outcome): void
    {
        $this->record($outcome);
    }

    /** @param SentSignalOutcome $outcome Terminal fact reaching either hook */
    protected function record(SentSignalOutcome $outcome): void
    {
        $this->heard[] = $outcome;
        $this->contexts[] = ExecutionContext::currentAgentId();
        $this->afterOutcome?->__invoke();
    }
}

final class OutcomeTestListener extends OutcomeTestAgent implements SentSignalDoneListener
{
    /** @param SentSignalOutcome $outcome Successful send observed by this listener */
    public function onSentSignalDone(SentSignalOutcome $outcome): void
    {
        $this->record($outcome);
    }
}

final class OutcomeTestProgress extends SignalData implements UnconfirmedSignalData
{
}
