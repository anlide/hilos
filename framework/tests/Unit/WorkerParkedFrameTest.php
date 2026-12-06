<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Generator;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\WorkerConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentCreationFailedException;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Feature\Definition\ModerationFeature;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Files\DTO\FilesPublishedSignalData;
use Hilos\Hilos;
use Hilos\Moderation\DTO\ModerationVerdictSignalData;
use Hilos\Moderation\ModerationKindKey;
use Hilos\Moderation\ModerationReason;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections as StateConnections;
use Hilos\Runtime\State\Item\HilosConnection as StateConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\State\Item\HilosModerationCheck;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\View\Actions\Collection\HilosConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosConnection;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\SystemSignalDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\TruthSource\RtTruthSourceRegistry;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Utils\LogLevel;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * A consumer waiting for its state holds its own frames and nobody else's (HIL-1012).
 *
 * The wait used to run inside the frame handler: it polled the daemon link for up to its whole
 * deadline, put every other frame of the link by for that long, and kept every agent of the worker
 * from ticking. Under a protected-mode freeze the owner of the state is stopped on purpose, so that
 * wait could not end any way but on its deadline, and a command for an agent living on this very
 * worker stood behind it. The cases pin the replacement: the frame that cannot be answered yet is
 * parked with the frames addressed to the same consumer, everything else goes straight through,
 * and a pass releases the wait once the state lands - or once the deadline passes, into the very
 * answers the blocking wait gave.
 */
final class WorkerParkedFrameTest extends TestCase
{
    public const string ACCEPT_KEY = 'ak-parked';

    private const string BOOTSTRAP_CONSUMER = 'test-bootstrap';

    private const string BOOTSTRAP_COLLECTION = 'test-bootstrap-state';

    /** @var int Number of the worker's first interest report, the one its registration sends */
    private const int FIRST_REPORT = 1;

    /**
     * The five seconds a worker gives a start the state it reads - not the ten its master gives a
     * worker to connect (HIL-1671). Written out rather than read from the shared constant, so a
     * budget moved there fails these cases instead of moving them along.
     */
    private const float DATA_WAIT_SECONDS = 5.0;

    /** How far either side of those five seconds a pass is taken. */
    private const float DATA_WAIT_MARGIN_SECONDS = 0.5;

    /** @var int The most RT passes a case runs for what one hand-over of parts owes */
    private const int MAX_OWED_PASSES = 16;

    /** @var class-string<Hilos> App class bound before this test touched it */
    private string $boundAppClass;

    private WorkerParkedFrameTestManager $manager;

    protected function setUp(): void
    {
        $this->boundAppClass = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, WorkerParkedFrameTestHilos::class);
        Hilos::$sr = new SignalRouter();
        // The wait only exists where the state is delivered, so the cases stand where a worker stands.
        SourceInterestRegistry::readsWhatIsDelivered();

        $this->manager = new WorkerParkedFrameTestManager();
    }

    /** Release the worker fixture's interests and the execution frame left by a resumed start. */
    protected function tearDown(): void
    {
        foreach ([WorkerParkedFrameTestReader::AGENT_TYPE, WorkerParkedFrameTestAgent::AGENT_TYPE] as $agentId) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agentId));
        }
        SourceInterestRegistry::releaseConsumer(SourceConsumer::page(self::ACCEPT_KEY));
        SourceInterestRegistry::releaseConsumer(self::BOOTSTRAP_CONSUMER);
        SourceInterestRegistry::readsWhatItMounts();
        Hilos::$sr = null;
        ExecutionContext::clear();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->boundAppClass);

        parent::tearDown();
    }

    public function testACommandForAnotherAgentIsHandledWhileAStartIsParked(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestAgent::AGENT_TYPE));
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestReader::AGENT_TYPE));

        $this->manager->handleDaemonMessage($this->systemSignal(WorkerParkedFrameTestAgent::AGENT_TYPE, 'ping'));

        $this->assertSame(['ping'], $this->manager->agent(WorkerParkedFrameTestAgent::AGENT_TYPE)?->heard);
        $this->assertNull(
            $this->manager->agent(WorkerParkedFrameTestReader::AGENT_TYPE),
            'The start waits for its state: nothing is created before it lands.',
        );
    }

    /**
     * An owner must not scan before the initial snapshot of this worker can replace its index.
     *
     * @param bool $restart Whether a stop separates the parked start from a later start
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAStartAndItsFramesWaitForInitialWorkerSources(bool $restart): void
    {
        // Registration sees every process-wide interest, including fixtures left by other suites.
        // Keep those ready for this case, then restore their state; only this snapshot is withheld.
        $states = new ReflectionProperty(SourceInterestRegistry::class, 'states');
        $previousStates = $states->getValue();
        try {
            foreach ([SourceChange::KIND_RT, SourceChange::KIND_DB] as $kind) {
                foreach (SourceInterestRegistry::collections($kind) as $collection) {
                    SourceInterestRegistry::markReady($kind, $collection);
                }
            }
            SourceInterestRegistry::register(SourceChange::KIND_RT, self::BOOTSTRAP_COLLECTION, self::BOOTSTRAP_CONSUMER);
            $this->manager->handleDaemonMessage(new WorkerRegisteredDTO(1));

            $agentId = WorkerParkedFrameTestAgent::AGENT_TYPE;
            $start = new AgentStartDTO($agentId);
            $this->manager->handleDaemonMessage($start);
            $this->manager->handleDaemonMessage(new AgentStopDTO($agentId, AgentStopDTO::DISCARD_RESTART_MIRRORS));
            $this->manager->handleDaemonMessage($start);
            if ($restart) {
                $this->manager->handleDaemonMessage(new AgentStopDTO($agentId));
                $this->manager->handleDaemonMessage($start);
            }
            $this->manager->handleDaemonMessage($this->systemSignal($agentId, 'after-start'));
            $this->manager->pass(microtime(true));
            $this->assertNull($this->manager->agent($agentId));
            $reports = fn(): array => array_column(array_filter($this->manager->client->sent, static fn(WorkerDTO|array $frame): bool =>
                is_array($frame) && in_array($frame[WorkerDTO::TYPE], [
                    WorkerConstants::MESSAGE_AGENT_STARTED,
                    WorkerConstants::MESSAGE_AGENT_STOPPED,
                ], true)), WorkerDTO::TYPE);
            $this->assertSame([], $reports());

            $this->streamSnapshotOf(self::BOOTSTRAP_COLLECTION);
            $this->assertTrue(
                SourceInterestRegistry::isReady(SourceChange::KIND_RT, self::BOOTSTRAP_COLLECTION),
                'The streamed snapshot is published, and readiness comes with it',
            );
            $this->manager->pass(microtime(true));

            $this->assertSame(['after-start'], $this->manager->agent($agentId)?->heard);
            $this->assertSame($restart
                ? [WorkerConstants::MESSAGE_AGENT_STARTED, WorkerConstants::MESSAGE_AGENT_STOPPED, WorkerConstants::MESSAGE_AGENT_STARTED]
                : [WorkerConstants::MESSAGE_AGENT_STARTED], $reports());
            $this->assertSame([], $this->manager->failures);
        } finally {
            $states->setValue(null, $previousStates);
        }
    }

    /**
     * An agent's own signal carries no connection, and while another consumer waits it has no page
     * to wait behind: it goes straight to its agent. It used to die on the way with a TypeError,
     * which a worker raised by the monopolistic pool's growth met on its very first frame (HIL-998).
     */
    public function testAnAgentSignalWithNoConnectionIsHandledWhileAStartIsParked(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestAgent::AGENT_TYPE));
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestReader::AGENT_TYPE));

        $this->manager->handleDaemonMessage(new DaemonAgentMessageDTO(WorkerParkedFrameTestAgent::AGENT_TYPE, new SignalDTO(
            new SignalSource(SignalSource::AGENT, WorkerParkedFrameTestReader::AGENT_TYPE),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('handoff'),
            new AgentSignalData(new SystemSignalDTO('handoff')),
        )));

        $this->assertSame(['handoff'], $this->manager->agent(WorkerParkedFrameTestAgent::AGENT_TYPE)?->agentSignals);
    }

    public function testAFrameForTheWaitingAgentIsHeldBehindItsStartAndReleasedInArrivalOrder(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestReader::AGENT_TYPE));
        $this->manager->handleDaemonMessage($this->systemSignal(WorkerParkedFrameTestReader::AGENT_TYPE, 'first'));
        $this->manager->handleDaemonMessage($this->systemSignal(WorkerParkedFrameTestReader::AGENT_TYPE, 'second'));

        $this->manager->pass(microtime(true));
        $this->assertNull($this->manager->agent(WorkerParkedFrameTestReader::AGENT_TYPE), 'No state, no deadline: still waiting.');

        SourceInterestRegistry::markReady(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION);
        $this->manager->pass(microtime(true));

        // Handled now, either frame would have met no agent and been dropped as `agent not found`.
        $this->assertSame(['first', 'second'], $this->manager->agent(WorkerParkedFrameTestReader::AGENT_TYPE)?->heard);
        $this->assertSame([], $this->manager->failures);
    }

    public function testAParkedStartLeavesTheHandlerAtOnceSoThePassGoesOnToTheAgents(): void
    {
        // The other half of what the wait cost: inside the handler, the pass never reached the
        // agent tick or the signal dispatch for the length of the wait. Parked, the handler returns
        // and the loop goes on as if the frame had not arrived yet.
        $startedAt = microtime(true);
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestReader::AGENT_TYPE));

        $this->assertLessThan(AgentConstants::START_DEADLINE_SECONDS / 2, microtime(true) - $startedAt);
        $this->assertTrue(
            SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION),
            'The interest is raised before the start parks, or the state would never be sent.',
        );
    }

    /**
     * The worker starts its own five-second clock when the first start parks.
     * A second start for that consumer leaves the deadline of the parked head in place.
     */
    public function testAStartWhoseStateNeverArrivesIsRefusedOnTheDeadlineAsItWasBefore(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestReader::AGENT_TYPE));
        [$since] = array_values(new ReflectionProperty(WorkerManager::class, 'parkedSince')->getValue($this->manager));
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestReader::AGENT_TYPE));

        $this->manager->pass($since + self::DATA_WAIT_SECONDS - self::DATA_WAIT_MARGIN_SECONDS);
        $this->assertSame([], $this->manager->failures, 'Short of five seconds the start still waits for its state.');
        $this->assertTrue(SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION));

        $this->manager->pass($since + self::DATA_WAIT_SECONDS);

        $this->assertNull($this->manager->agent(WorkerParkedFrameTestReader::AGENT_TYPE));
        $this->assertCount(1, $this->manager->failures);
        $this->assertInstanceOf(AgentCreationFailedException::class, $this->manager->failures[0]->failure);
        $this->assertFalse(
            SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION),
            'An agent that never started must not leave this worker asking for frames on its behalf.',
        );
        $this->assertCount(1, $this->manager->client->sentOf(WorkerAgentStartFailedDTO::class));

        // Released once: a later pass has nothing left to refuse.
        $this->manager->pass($since + 2 * self::DATA_WAIT_SECONDS);
        $this->assertCount(1, $this->manager->failures);
    }

    /** Registration reports the same outstanding sources at warning and error level. */
    public function testInitialSourceTimeoutNamesOnlyTheMissingSources(): void
    {
        $states = new ReflectionProperty(SourceInterestRegistry::class, 'states');
        $previousStates = $states->getValue();
        try {
            foreach ([SourceChange::KIND_RT, SourceChange::KIND_DB] as $kind) {
                foreach (SourceInterestRegistry::collections($kind) as $collection) {
                    SourceInterestRegistry::markReady($kind, $collection);
                }
            }
            SourceInterestRegistry::register(SourceChange::KIND_RT, 'unitBootstrapShared', self::BOOTSTRAP_CONSUMER);
            SourceInterestRegistry::register(SourceChange::KIND_RT, 'unitBootstrapReady', self::BOOTSTRAP_CONSUMER);
            SourceInterestRegistry::register(SourceChange::KIND_DB, 'unitBootstrapZeta', self::BOOTSTRAP_CONSUMER);
            SourceInterestRegistry::register(SourceChange::KIND_DB, 'unitBootstrapShared', self::BOOTSTRAP_CONSUMER);
            SourceInterestRegistry::register(SourceChange::KIND_DB, 'unitBootstrapAlpha', self::BOOTSTRAP_CONSUMER);
            $this->manager->handleDaemonMessage(new WorkerRegisteredDTO(1));
            [$since] = array_values(new ReflectionProperty(WorkerManager::class, 'parkedSince')->getValue($this->manager));

            SourceInterestRegistry::markReady(SourceChange::KIND_RT, 'unitBootstrapReady');
            SourceInterestRegistry::markReady(SourceChange::KIND_DB, 'unitBootstrapShared');
            $early = $this->captureLogs(function () use ($since): void {
                $this->manager->pass($since + self::DATA_WAIT_SECONDS - self::DATA_WAIT_MARGIN_SECONDS);
            });
            self::assertStringNotContainsString('Source interest: gave up', $early);
            $log = $this->captureLogs(function () use ($since): void {
                $this->manager->pass($since + self::DATA_WAIT_SECONDS);
            });

            $missing = preg_quote('rt [unitBootstrapShared], db [unitBootstrapZeta, unitBootstrapAlpha]', '/');
            $this->assertMatchesRegularExpression(
                '/\[WARNING\] Source interest: gave up after \d+ms without ' . $missing . '\R'
                . '\[[^\r\n]+\] \[ERROR\] Worker started without the sources it reads: ' . $missing . '\R/',
                $log,
            );
        } finally {
            $states->setValue(null, $previousStates);
        }
    }

    public function testAParkedSubscriptionRunsOnceItsStateLandsAndTheReplacedPageLetsGoOnce(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestAgent::AGENT_TYPE));
        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestQuietPage::PAGE));

        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestReadingPage::PAGE));

        $agent = $this->manager->agent(WorkerParkedFrameTestAgent::AGENT_TYPE);
        $this->assertSame([WorkerParkedFrameTestQuietPage::PAGE], $agent?->subscribedPages);
        $this->assertSame([self::ACCEPT_KEY], $this->manager->unsubscribedFrom(WorkerParkedFrameTestQuietPage::PAGE));

        SourceInterestRegistry::markReady(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION);
        $this->manager->pass(microtime(true));

        $this->assertSame(
            [WorkerParkedFrameTestQuietPage::PAGE, WorkerParkedFrameTestReadingPage::PAGE],
            $agent?->subscribedPages,
        );
        $this->assertSame([self::ACCEPT_KEY], $this->manager->unsubscribedFrom(WorkerParkedFrameTestQuietPage::PAGE));
        $this->assertSame([], $this->manager->failures);
    }

    public function testSourceWaitKeepsTheTokenAndCompletesOnlyAfterTheRealPageRuns(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestAgent::AGENT_TYPE));
        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestReadingPage::PAGE, 'source-token'));
        // Source acquisition can announce staleness, but cannot claim the page handler finished.
        self::assertSame('rt_staleness', Hilos::$sr->getNextQueuedSignal()?->signalName->getName());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame([], $this->manager->agent(WorkerParkedFrameTestAgent::AGENT_TYPE)?->subscribedPages);
        SourceInterestRegistry::markReady(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION);
        $this->manager->pass(microtime(true));
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== 'rt_staleness') {
                $signals[] = $signal;
            }
        }
        self::assertCount(2, $signals);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signals[0]->signalName->getName());
        $marker = $signals[1];
        self::assertSame(SignalConstants::DELIVERY_COMPLETE, $marker?->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $marker?->data);
        self::assertSame(self::ACCEPT_KEY, $marker->data->targetAcceptKey);
        self::assertInstanceOf(DeliveryCompleteSignalData::class, $marker->data->data);
        self::assertSame('source-token', $marker->data->data->deliveryId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testASecondSubscriptionHeldBehindAReleasedOneWaitsForItsOwnState(): void
    {
        // Released on its deadline, the first subscription is answered without its state; the one
        // held behind it is a request of its own, and gets a wait of its own rather than riding
        // the release of the first.
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestAgent::AGENT_TYPE));
        $askedFrom = microtime(true);
        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestReadingPage::PAGE));
        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestReadingPage::PAGE));
        $askedBy = microtime(true);

        $this->manager->pass($askedFrom + self::DATA_WAIT_SECONDS - self::DATA_WAIT_MARGIN_SECONDS);
        $agent = $this->manager->agent(WorkerParkedFrameTestAgent::AGENT_TYPE);
        $this->assertSame([], $agent?->subscribedPages, 'Short of five seconds neither subscription runs.');

        $this->manager->pass($askedBy + self::DATA_WAIT_SECONDS + self::DATA_WAIT_MARGIN_SECONDS);

        $this->assertCount(1, $agent?->subscribedPages ?? [], 'Only the released subscription runs.');

        SourceInterestRegistry::markReady(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION);
        $this->manager->pass(microtime(true));

        $this->assertSame(
            [WorkerParkedFrameTestReadingPage::PAGE, WorkerParkedFrameTestReadingPage::PAGE],
            $agent?->subscribedPages,
        );
    }

    public function testAConnectionThatClosesTakesItsParkedFramesWithIt(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestAgent::AGENT_TYPE));
        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestReadingPage::PAGE));

        // Not held behind its own connection: nobody is left to answer.
        $this->manager->handleDaemonMessage($this->connectionClose());

        $agent = $this->manager->agent(WorkerParkedFrameTestAgent::AGENT_TYPE);
        $this->assertSame([self::ACCEPT_KEY], $agent?->closedConnections);
        $this->assertFalse(
            SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION),
            'Nothing will read the state the dropped subscription asked for.',
        );

        SourceInterestRegistry::markReady(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION);
        $this->manager->pass(microtime(true) + self::DATA_WAIT_SECONDS + self::DATA_WAIT_MARGIN_SECONDS);

        $this->assertSame([], $agent?->subscribedPages, 'A dropped subscription is never run at a closed socket.');
    }

    public function testPageCloseReportsEachRemovedConfirmedSignalOnceBeforeLateReadiness(): void
    {
        $agentId = WorkerParkedFrameTestAgent::AGENT_TYPE;
        $this->manager->handleDaemonMessage(new AgentStartDTO($agentId));
        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestReadingPage::PAGE));
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, WorkerParkedFrameTestReader::AGENT_TYPE),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL), new SignalName('page-note'),
            new AgentSignalData(new WebSocketCloseSignalDTO(self::ACCEPT_KEY)),
        );
        foreach ([1 => 101, 2 => 100, 3 => 99] as $id => $deadline) {
            $this->manager->handleDaemonMessage(new DaemonAgentMessageDTO($agentId, $signal, deliveryId: $id, deadlineAtMs: $deadline));
        }
        $this->manager->handleDaemonMessage(new DaemonAgentMessageDTO($agentId, $signal));
        $this->manager->handleDaemonMessage($this->connectionClose());
        $dispatch = new ReflectionMethod(WorkerManager::class, 'dispatchSignals');
        $dispatch->invoke($this->manager);
        $this->manager->handleDaemonMessage($this->connectionClose());
        SourceInterestRegistry::markReady(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION);
        $this->manager->pass(microtime(true));
        $dispatch->invoke($this->manager);

        self::assertEquals([
            new WorkerAgentSignalOutcomeDTO(1, DeliveryOutcome::Refused, DeliveryRefusalReason::PageConnectionClosed),
            new WorkerAgentSignalOutcomeDTO(2, DeliveryOutcome::Expired), new WorkerAgentSignalOutcomeDTO(3, DeliveryOutcome::Expired),
        ], $this->manager->client->sentOf(WorkerAgentSignalOutcomeDTO::class));
        self::assertSame([], $this->manager->agent($agentId)?->agentSignals);
        self::assertFalse(SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION));
    }

    /**
     * An answered page keeps no reader interest after its connection closes (HIL-1142).
     */
    public function testAConnectionThatClosesOnAnAnsweredPageLetsGoOfWhatItRead(): void
    {
        $this->manager->handleDaemonMessage(new AgentStartDTO(WorkerParkedFrameTestAgent::AGENT_TYPE));
        $this->manager->handleDaemonMessage($this->pageSubscribe(WorkerParkedFrameTestReadingPage::PAGE));

        SourceInterestRegistry::markReady(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION);
        $this->manager->pass(microtime(true));

        $this->assertSame(
            [WorkerParkedFrameTestReadingPage::PAGE],
            $this->manager->agent(WorkerParkedFrameTestAgent::AGENT_TYPE)?->subscribedPages,
        );

        $this->manager->handleDaemonMessage($this->connectionClose());

        $this->assertNotContains(
            SourceConsumer::page(self::ACCEPT_KEY),
            SourceInterestRegistry::consumersOf(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION),
        );
        $this->assertFalse(SourceInterestRegistry::isDeclared(SourceChange::KIND_RT, WorkerParkedFrameTestReader::COLLECTION));
    }

    public function testAModerationOwnerWaitsForItsPredecessorsRowsBeforeTakingTheClaim(): void
    {
        $states = new ReflectionProperty(SourceInterestRegistry::class, 'states');
        $previousStates = $states->getValue();
        $previousRt = Hilos::$rt;
        $agentId = WorkerParkedModerationTestOwner::AGENT_TYPE;
        $collection = HilosModerationCheck::RT_COLLECTION;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, WorkerParkedModerationTestHilos::class);
        try {
            Hilos::$rt = new WorkerParkedModerationTestRuntime();
            Hilos::$rt->configure();
            $check = HilosModerationCheck::create(
                self::ACCEPT_KEY, 1, ModerationKindKey::PROFILE_PHOTO, 'previous-request', $agentId,
                null, null, 100, 200,
            );
            RtSyncApplicator::applyCreated(new RtSyncCreatedSignalData($collection, $check->getId(), $check->toArray()), false);
            $cut = Hilos::$rt;

            $cold = $previousStates;
            unset($cold[SourceChange::KIND_RT][$collection]);
            $states->setValue(null, $cold);
            Hilos::$rt = new WorkerParkedModerationTestRuntime();
            Hilos::$rt->configure();
            $this->manager->handleDaemonMessage(new AgentStartDTO($agentId));
            $this->manager->handleDaemonMessage($this->systemSignal($agentId, $check->getId()));

            $this->assertNull($this->manager->agent($agentId));
            $this->assertSame([], RtTruthSourceRegistry::setKeyByCollectionOf($agentId));
            $this->assertSame([], array_keys(
                array_filter($this->manager->client->sent, static fn (WorkerDTO|array $frame): bool =>
                    is_array($frame) && $frame[WorkerDTO::TYPE] === WorkerConstants::MESSAGE_AGENT_STARTED),
            ));

            $this->streamSnapshotOf($collection, $cut);
            $this->assertTrue(SourceInterestRegistry::isReady(SourceChange::KIND_RT, $collection));
            $this->manager->handleDaemonMessage($this->systemSignal($agentId, 'after-snapshot'));
            $this->assertNull($this->manager->agent($agentId));

            $this->manager->pass(microtime(true));
            $owner = $this->manager->agent($agentId);
            $this->assertInstanceOf(WorkerParkedModerationTestOwner::class, $owner);
            $this->assertSame(['previous-request'], $owner->checksAtStart);
            $this->assertSame([$check->getId(), 'after-snapshot'], $owner->heard);
            $this->assertSame([$collection => $agentId], RtTruthSourceRegistry::setKeyByCollectionOf($agentId));
            $this->assertCount(1, array_keys(
                array_filter($this->manager->client->sent, static fn (WorkerDTO|array $frame): bool =>
                    is_array($frame) && $frame[WorkerDTO::TYPE] === WorkerConstants::MESSAGE_AGENT_STARTED),
            ));

            $this->manager->handleDaemonMessage(new AgentStopDTO($agentId));
            $this->assertNull($this->manager->agent($agentId));
            $this->assertSame([], RtTruthSourceRegistry::setKeyByCollectionOf($agentId));
            $this->manager->handleDaemonMessage(new AgentStartDTO($agentId));
            $successor = $this->manager->agent($agentId);
            $this->assertInstanceOf(WorkerParkedModerationTestOwner::class, $successor);
            $this->assertNotSame($owner, $successor);
            $this->assertSame(['previous-request'], $successor->checksAtStart);
            $this->assertSame([], $successor->heard);
            $this->manager->handleDaemonMessage(new DaemonAgentMessageDTO($agentId, new SignalDTO(
                new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HilosSignalConstants::HILOS_MODERATION_VERDICT),
                new AgentSignalData(new ModerationVerdictSignalData(
                    self::ACCEPT_KEY, $check->kind, $check->requestId, true, ModerationReason::OK,
                )),
            )));
            $this->assertSame([HilosSignalConstants::HILOS_MODERATION_VERDICT], $successor->agentSignals);
            $this->assertSame([], $owner->agentSignals);
        } finally {
            RtTruthSourceRegistry::unregisterAgent($agentId);
            $states->setValue(null, $previousStates);
            Hilos::$rt = $previousRt;
        }
    }

    public static function connectionsStartupModes(): iterable
    {
        yield 'live predecessor' => [true, true];
        yield 'empty snapshot' => [true, false];
        yield 'moderation off' => [false, false];
    }

    #[DataProvider('connectionsStartupModes')]
    public function testConnectionsOwnerNeedsTheActualSnapshotAfterTheLinkWait(bool $moderation, bool $live): void
    {
        $states = new ReflectionProperty(SourceInterestRegistry::class, 'states');
        $previousStates = $states->getValue();
        $previousRt = Hilos::$rt;
        $agentId = WorkerParkedConnectionOwner::AGENT_TYPE;
        $collection = WorkerParkedModerationTestRuntime::CONNECTIONS;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(
            null, $moderation ? WorkerParkedModerationTestHilos::class : WorkerParkedFrameTestHilos::class,
        );
        try {
            $cut = new WorkerParkedModerationTestRuntime();
            $cut->configure();
            Hilos::$rt = $cut;
            if ($live) {
                $connection = WorkerParkedConnectionState::create(self::ACCEPT_KEY, 17);
                RtSyncApplicator::applyCreated(new RtSyncCreatedSignalData($collection, $connection->getId(), $connection->toArray()), false);
            }

            Hilos::$rt = new WorkerParkedModerationTestRuntime();
            Hilos::$rt->configure();
            Hilos::$rt->declareProcessWideReads();
            foreach ([SourceChange::KIND_RT, SourceChange::KIND_DB] as $kind) {
                foreach (SourceInterestRegistry::collections($kind) as $key) {
                    if ($key !== $collection) {
                        SourceInterestRegistry::markReady($kind, $key);
                    }
                }
            }
            $this->assertFalse(SourceInterestRegistry::isReady(SourceChange::KIND_RT, $collection));
            $since = microtime(true);
            $this->manager->handleDaemonMessage(new WorkerRegisteredDTO(1));
            $start = new AgentStartDTO($agentId, $live ? [self::ACCEPT_KEY] : []);
            $this->manager->handleDaemonMessage($start);
            $this->manager->pass($since + self::DATA_WAIT_SECONDS + self::DATA_WAIT_MARGIN_SECONDS);

            if (!$moderation) {
                $this->assertInstanceOf(WorkerParkedConnectionOwner::class, $this->manager->agent($agentId));
                return;
            }

            $this->assertNull($this->manager->agent($agentId));
            $this->assertFalse(RtTruthSourceRegistry::allowsOperation($collection, $agentId, TruthSourceOperation::Add));
            $this->assertSame([], RtTruthSourceRegistry::setKeyByCollectionOf($agentId));
            $this->assertSame([], array_keys(array_filter($this->manager->client->sent, static fn (WorkerDTO|array $frame): bool =>
                is_array($frame) && $frame[WorkerDTO::TYPE] === WorkerConstants::MESSAGE_AGENT_STARTED)));

            if (!$live) {
                $this->manager->pass($since + self::DATA_WAIT_SECONDS + self::DATA_WAIT_MARGIN_SECONDS);
                $this->assertNull($this->manager->agent($agentId));
                $this->assertCount(1, $this->manager->client->sentOf(WorkerAgentStartFailedDTO::class));
                $this->manager->handleDaemonMessage($start);
                $this->assertNull($this->manager->agent($agentId));
            }

            $this->streamSnapshotOf($collection, $cut);
            $this->manager->pass(microtime(true));
            $successor = $this->manager->agent($agentId);
            $this->assertInstanceOf(WorkerParkedConnectionOwner::class, $successor);
            $this->assertSame($live ? 17 : null, $successor->personAtStart);

            $this->manager->handleDaemonMessage(new AgentStopDTO($agentId));
            $this->manager->handleDaemonMessage($start);
            $warm = $this->manager->agent($agentId);
            $this->assertInstanceOf(WorkerParkedConnectionOwner::class, $warm);
            $this->assertSame($successor->personAtStart, $warm->personAtStart);
        } finally {
            RtTruthSourceRegistry::unregisterAgent($agentId);
            $states->setValue(null, $previousStates);
            Hilos::$rt = $previousRt;
        }
    }

    public function testModerationStartTimeoutRefusesWithoutRetainingItsFrames(): void
    {
        $states = new ReflectionProperty(SourceInterestRegistry::class, 'states');
        $previousStates = $states->getValue();
        $cold = $previousStates;
        unset($cold[SourceChange::KIND_RT][HilosModerationCheck::RT_COLLECTION]);
        $states->setValue(null, $cold);
        $agentId = WorkerParkedModerationTestOwner::AGENT_TYPE;
        try {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, WorkerParkedModerationTestHilos::class);
            $since = microtime(true);
            $this->manager->handleDaemonMessage(new AgentStartDTO($agentId));
            $this->manager->handleDaemonMessage($this->systemSignal($agentId, 'refused-start-frame'));
            $this->manager->handleDaemonMessage(new DaemonAgentMessageDTO($agentId, new SignalDTO(
                new SignalSource(SignalSource::AGENT),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName('attachments_published'),
                new AgentSignalData(new FilesPublishedSignalData(self::ACCEPT_KEY, ['u1'], [1], null, 'accepted-hold')),
            )));
            $this->manager->pass($since + self::DATA_WAIT_SECONDS + self::DATA_WAIT_MARGIN_SECONDS);

            $this->assertNull($this->manager->agent($agentId));
            $this->assertSame([], RtTruthSourceRegistry::setKeyByCollectionOf($agentId));
            $this->assertCount(1, $this->manager->client->sentOf(WorkerAgentStartFailedDTO::class));
            $this->assertInstanceOf(AgentCreationFailedException::class, $this->manager->failures[0]->failure);

            // The same declaration in a project without moderation receives the new incarnation's frame.
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, WorkerParkedFrameTestHilos::class);
            $this->manager->handleDaemonMessage(new AgentStartDTO($agentId));
            $this->manager->handleDaemonMessage($this->systemSignal($agentId, 'new-start-frame'));
            $this->assertSame(['new-start-frame'], $this->manager->agent($agentId)?->heard);
            $this->assertSame([], $this->manager->agent($agentId)?->agentSignals);
        } finally {
            RtTruthSourceRegistry::unregisterAgent($agentId);
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agentId));
            $states->setValue(null, $previousStates);
        }
    }

    /**
     * @param Closure(): void $work Worker pass whose log is observed
     * @return string Log produced during that pass
     */
    private function captureLogs(Closure $work): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'hilos-source-wait-');
        $this->assertNotFalse($logFile);
        $previousLogFile = new ReflectionProperty(Logger::class, 'logFile')->getValue();
        $previousShowLogLevel = new ReflectionProperty(Logger::class, 'showLogLevel')->getValue();
        $previousWriteLevel = Logger::writeLevel();
        Logger::setLogFile($logFile);
        Logger::setShowLogLevel(true);
        Logger::setWriteLevel(LogLevel::Warning);
        try {
            $work();
            $log = file_get_contents($logFile);
            $this->assertNotFalse($log);

            return $log;
        } finally {
            if ($previousLogFile === null) {
                Logger::resetLogFile();
            } else {
                Logger::setLogFile($previousLogFile);
            }
            Logger::setShowLogLevel($previousShowLogLevel);
            Logger::setWriteLevel($previousWriteLevel);
            unlink($logFile);
        }
    }

    /**
     * @param string $agentId Agent the signal is addressed to
     * @param string $name Signal name the agent records
     * @return DaemonAgentMessageDTO System signal as the daemon hands it to the worker
     */
    private function systemSignal(string $agentId, string $name): DaemonAgentMessageDTO
    {
        return new DaemonAgentMessageDTO($agentId, new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::SYSTEM),
            new SignalName($name),
            new SystemSignalDTO($name),
        ));
    }

    /**
     * @param string $page Page the connection subscribes to
     * @param ?string $deliveryId Optional internal delivery token
     * @return DaemonAgentMessageDTO Page subscription of the test connection
     */
    private function pageSubscribe(string $page, ?string $deliveryId = null): DaemonAgentMessageDTO
    {
        return new DaemonAgentMessageDTO(WorkerParkedFrameTestAgent::AGENT_TYPE, new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
            new SignalName($page),
            new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, $page, deliveryId: $deliveryId),
        ));
    }

    /**
     * The master's answer to the worker's first report: a snapshot of the collection, an operation of
     * the link's RT stream, its parts handed to the worker as they are written.
     *
     * @param string $collectionKey Collection the snapshot is cut of
     * @param ?RtContext $cut Master's runtime copy when it differs from the worker's
     */
    private function streamSnapshotOf(string $collectionKey, ?RtContext $cut = null): void
    {
        $parts = [];
        $master = new RtSyncStreamChannel(
            static function (RtSyncStreamFrame $frame) use (&$parts): void {
                $parts[] = $frame;
            },
            static fn (): null => null,
        );
        $previousRt = Hilos::$rt;
        Hilos::$rt = $cut ?? $previousRt;
        try {
            $master->sendSnapshot($collectionKey, RtSnapshotScope::whole(), announcement: self::FIRST_REPORT);
        } finally {
            Hilos::$rt = $previousRt;
        }
        foreach ($parts as $part) {
            $this->manager->handleDaemonMessage(new WorkerRtSyncStreamDTO($part));
        }
        // A pass ends at its wall-clock budget, so one pass under a loaded box may stop short of
        // the publication an idle one reaches; the loop takes what the worker's next iterations would.
        $pass = new ReflectionMethod(WorkerManager::class, 'runRtPass');
        $owes = new ReflectionMethod(WorkerManager::class, 'hasRtPassWork');
        for ($passes = 0; $passes < self::MAX_OWED_PASSES && $owes->invoke($this->manager); $passes++) {
            $pass->invoke($this->manager);
        }
        $this->assertFalse($owes->invoke($this->manager), 'The passes the worker owed are run');
    }

    /**
     * @return DaemonAgentMessageDTO Close of the test connection
     */
    private function connectionClose(): DaemonAgentMessageDTO
    {
        return new DaemonAgentMessageDTO(WorkerParkedFrameTestAgent::AGENT_TYPE, new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::CONNECTION_CLOSE),
            new SignalName(SignalTypeConstants::CONNECTION_CLOSE),
            new WebSocketCloseSignalDTO(self::ACCEPT_KEY),
        ));
    }
}

/**
 * Project facade registering the two agents and the two pages the cases start and subscribe.
 *
 * Abstract because only its registry constants are read.
 */
abstract class WorkerParkedFrameTestHilos extends Hilos
{
    public const array AGENTS = [
        WorkerParkedFrameTestAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => WorkerParkedFrameTestAgent::class],
        WorkerParkedFrameTestReader::AGENT_TYPE => [AgentRegistryKey::WORKER => WorkerParkedFrameTestReader::class],
        WorkerParkedModerationTestOwner::AGENT_TYPE => [AgentRegistryKey::WORKER => WorkerParkedModerationTestOwner::class],
        WorkerParkedConnectionOwner::AGENT_TYPE => [AgentRegistryKey::WORKER => WorkerParkedConnectionOwner::class],
    ];

    public const array PAGES = [
        WorkerParkedFrameTestQuietPage::PAGE => WorkerParkedFrameTestQuietPage::class,
        WorkerParkedFrameTestReadingPage::PAGE => WorkerParkedFrameTestReadingPage::class,
    ];
}

abstract class WorkerParkedModerationTestHilos extends WorkerParkedFrameTestHilos
{
    protected const array FEATURES = [HilosFeature::MODERATION];
}

/**
 * Worker manager with a daemon link that answers nothing, and a pass the case can take by hand.
 */
final class WorkerParkedFrameTestManager extends WorkerManager
{
    /** Link standing in for the daemon's: connected, and recording what the worker sends */
    public readonly WorkerParkedFrameTestClient $client;

    /** @var list<ContainedFailure> Failures the worker contained, in order */
    public array $failures = [];

    /** @var array<string, WorkerParkedFrameTestPageFactory> Page factories by the agent they serve */
    private array $pageFactories = [];

    public function __construct()
    {
        parent::__construct(1);
        $this->client = new WorkerParkedFrameTestClient();
        $this->daemonClient = $this->client;
    }

    protected function agentSignalTimeMs(): int
    {
        return 100;
    }

    /**
     * Takes the release step of one loop pass.
     *
     * @param float $now Microtime the pass stands at
     */
    public function pass(float $now): void
    {
        $this->releaseParkedFrames($now);
    }

    /**
     * @param string $agentId Agent id to look up
     * @return ?WorkerParkedFrameTestAgent The started agent, or null when this worker holds none
     */
    public function agent(string $agentId): ?WorkerParkedFrameTestAgent
    {
        $agent = $this->agentManager->getAgent($agentId);

        return $agent instanceof WorkerParkedFrameTestAgent ? $agent : null;
    }

    /**
     * @param string $page Page to ask about
     * @return list<string> Accept keys that page was torn down for, across every page factory
     */
    public function unsubscribedFrom(string $page): array
    {
        $acceptKeys = [];
        foreach ($this->pageFactories as $factory) {
            $acceptKeys = [...$acceptKeys, ...($factory->unsubscribed[$page] ?? [])];
        }

        return $acceptKeys;
    }

    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    protected function createAgentManager(): AgentManager
    {
        return new WorkerParkedFrameTestAgentManager();
    }

    /**
     * @param AgentInterface $agent Agent the router serves pages for
     * @return PageSignalRouter Router over a fixture page factory
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        $factory = new WorkerParkedFrameTestPageFactory($agent);
        $this->pageFactories[$agent->getId()] = $factory;

        return new PageSignalRouter($factory, new ActionRouteConfig());
    }

    /**
     * @param ContainedFailure $failure Failure the loop contained
     */
    protected function onTickFailure(ContainedFailure $failure): void
    {
        $this->failures[] = $failure;
    }
}

/**
 * Daemon link that is always up and keeps what the worker sent.
 */
final class WorkerParkedFrameTestClient extends WorkerDaemonClient
{
    /** @var list<WorkerDTO|array<string, mixed>> Messages the worker sent, in order */
    public array $sent = [];

    /**
     * @param WorkerDTO|array<string, mixed> $data Message the worker sent
     */
    public function send(WorkerDTO|array $data): void
    {
        $this->sent[] = $data;
    }

    public function isConnected(): bool
    {
        return true;
    }

    /**
     * @param class-string<WorkerDTO> $class Message class to pick
     * @return list<WorkerDTO> Messages of that class the worker sent
     */
    public function sentOf(string $class): array
    {
        return array_values(array_filter($this->sent, static fn(WorkerDTO|array $message): bool => $message instanceof $class));
    }
}

final class WorkerParkedFrameTestAgentManager extends AgentManager
{
    /**
     * @param string $agentType Agent type the worker was asked to start
     * @param ?string $agentIndex Agent index (unused)
     * @return AgentInterface Fixture agent of that type
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return match ($agentType) {
            WorkerParkedFrameTestReader::AGENT_TYPE => new WorkerParkedFrameTestReader(),
            WorkerParkedModerationTestOwner::AGENT_TYPE => new WorkerParkedModerationTestOwner(),
            WorkerParkedConnectionOwner::AGENT_TYPE => new WorkerParkedConnectionOwner(),
            default => new WorkerParkedFrameTestAgent(),
        };
    }
}

/**
 * Agent that reads nothing, so it starts at once, and records what reaches it.
 */
class WorkerParkedFrameTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'unit_parked_live';

    /** @var list<string> Names of the system signals it was handed, in order */
    public array $heard = [];

    /** @var list<string> Pages its connections subscribed to, in order */
    public array $subscribedPages = [];

    /** @var list<string> Accept keys of the connections it was told closed */
    public array $closedConnections = [];

    /** @var list<string> Names of the agent signals it was handed, in order */
    public array $agentSignals = [];

    public function onSignalSystem(SignalDataInterface $data, string $source, string $name): void
    {
        $this->heard[] = $name;
    }

    public function onSignalPageSubscribe(WebSocketPageSubscribeSignalDTO $data, string $source, string $name): void
    {
        $this->subscribedPages[] = $data->page ?? $name;
    }

    public function onSignalConnectionClose(WebSocketCloseSignalDTO $data, string $source, string $name): void
    {
        $this->closedConnections[] = $data->acceptKey;
    }

    /**
     * @param AgentSignalData $data Signal data; unused here
     * @param string $sender Sender in full; unused here
     * @param string $name Signal name the agent records
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        $this->agentSignals[] = $name;
    }

    public function onStop(): void
    {
    }
}

/** Runtime for a worker and a separately cut master snapshot. */
final class WorkerParkedModerationTestRuntime extends RtContext
{
    public const string CONNECTIONS = 'parkedTestConnections';

    public function configure(): void
    {
        new ModerationFeature()->mount($this);
        $this->_stateCollections[self::CONNECTIONS] = WorkerParkedConnectionStates::init();
        $this->setRepresent(
            self::CONNECTIONS,
            WorkerParkedConnections::class,
            WorkerParkedConnectionsActions::class,
            WorkerParkedConnectionActions::class,
        );
    }
}

/** Moderation recipient taking over one set of checks. */
final class WorkerParkedModerationTestOwner extends WorkerParkedFrameTestAgent
{
    public const string AGENT_TYPE = 'unit_parked_moderation_owner';

    public const array OWNS_RT_SET = [HilosModerationCheck::RT_COLLECTION => TruthSourceOperation::BY_KIND];

    /** @var list<string> Check requests visible from the start hook */
    public array $checksAtStart = [];

    public function ownedRtSetKey(string $collection): string
    {
        return self::AGENT_TYPE;
    }

    public function onStart(): void
    {
        if (!Hilos::hasFeature(HilosFeature::MODERATION)) {
            return;
        }
        foreach (Hilos::$rt->hilosModerationChecks as $check) {
            $this->checksAtStart[] = $check->requestId;
        }
    }
}

/** The same claim widths and Add combination as Chat. */
final class WorkerParkedConnectionOwner extends WorkerParkedFrameTestAgent
{
    public const string AGENT_TYPE = 'unit_parked_connection_owner';

    public const array OWNS_RT = [WorkerParkedModerationTestRuntime::CONNECTIONS => TruthSourceOperation::BY_KIND];

    public const array OWNS_RT_SET = [HilosModerationCheck::RT_COLLECTION => TruthSourceOperation::BY_KIND];

    public ?int $personAtStart = null;

    public function ownedRtSetKey(string $collection): string
    {
        return self::AGENT_TYPE;
    }

    public function onStart(): void
    {
        $this->personAtStart = Hilos::$rt->connectionsRegistry()?->offsetGet(WorkerParkedFrameTest::ACCEPT_KEY)?->userId;
    }
}

final class WorkerParkedConnectionState extends StateConnection
{
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

final class WorkerParkedConnectionStates extends StateConnections
{
    public const string STATE_CLASS = WorkerParkedConnectionState::class;
}

final class WorkerParkedConnection extends HilosConnection
{
}

final class WorkerParkedConnections extends HilosConnections
{
    protected function createRtItem(RtState $state): WorkerParkedConnection
    {
        return new WorkerParkedConnection($state);
    }
}

final class WorkerParkedConnectionsActions extends HilosConnectionsActions
{
}

final class WorkerParkedConnectionActions extends HilosConnectionActions
{
}

/**
 * Agent whose start waits for one RT collection, which nothing in the case delivers unless told to.
 */
final class WorkerParkedFrameTestReader extends WorkerParkedFrameTestAgent
{
    public const string AGENT_TYPE = 'unit_parked_reader';

    public const string COLLECTION = 'unitParkedRows';

    public const array READS_RT = [self::COLLECTION];
}

/**
 * Page factory over the two fixture pages, recording which connections each page was torn down for.
 *
 * @extends AbstractPageFactory<AgentInterface>
 */
final class WorkerParkedFrameTestPageFactory extends AbstractPageFactory
{
    /** @var array<string, list<string>> Accept keys each page was torn down for */
    public array $unsubscribed = [];

    /**
     * @param string $pageName Page name
     * @return AbstractPage Fixture page
     * @throws PageNotFoundException When an unexpected page is requested
     */
    protected function createPage(string $pageName): AbstractPage
    {
        return match ($pageName) {
            WorkerParkedFrameTestQuietPage::PAGE => new WorkerParkedFrameTestQuietPage($this->agent, $this),
            WorkerParkedFrameTestReadingPage::PAGE => new WorkerParkedFrameTestReadingPage($this->agent, $this),
            default => throw new PageNotFoundException($pageName),
        };
    }

    /**
     * @param string $pageName Page name
     * @return bool True for the two fixture pages
     */
    public function hasPage(string $pageName): bool
    {
        return in_array($pageName, [WorkerParkedFrameTestQuietPage::PAGE, WorkerParkedFrameTestReadingPage::PAGE], true);
    }
}

/**
 * Page that reads nothing, so a subscription to it is answered at once.
 */
class WorkerParkedFrameTestQuietPage extends AbstractPage
{
    public const string PAGE = 'unit_parked_quiet';

    /**
     * @param AgentInterface $agent Agent serving the page
     * @param WorkerParkedFrameTestPageFactory $factory Factory keeping the teardown record
     */
    public function __construct(AgentInterface $agent, private readonly WorkerParkedFrameTestPageFactory $factory)
    {
        parent::__construct($agent);
    }

    /**
     * @param string $acceptKey Connection the page is torn down for
     */
    public function onUnsubscribe(string $acceptKey): void
    {
        $this->factory->unsubscribed[static::PAGE][] = $acceptKey;
    }
}

/**
 * Page that reads the collection the case withholds, so a subscription to it waits.
 */
final class WorkerParkedFrameTestReadingPage extends WorkerParkedFrameTestQuietPage
{
    public const string PAGE = 'unit_parked_reading';

    public const array READS_RT = [WorkerParkedFrameTestReader::COLLECTION];
}
