<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\AgentInterface;
use Hilos\Core\Agent\AgentManager;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\ActionErrorSignalDataInterface;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Database\ChangeLog\CustomTriggerRowsSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Objects;
use Hilos\Hilos;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\DeliveryRefusalReason;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Utils\Logger;
use ReflectionMethod;
use PHPUnit\Framework\TestCase;

/**
 * Page-owned answers pass through their serving agent without reaching its handler (HIL-1541).
 */
final class WorkerManagerPageOwnedAgentSignalTest extends TestCase
{
    private string $logDirectory;
    private PageOwnedSignalTestWorkerManager $manager;
    /** @var list<WorkerDTO> Frames sent through the worker's daemon connection */
    private array $sent = [];

    /** Creates a separate directory for the main log and the agent's error stream. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->logDirectory = sys_get_temp_dir() . '/hilos-page-owned-signal-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory, 0777, true);
        Logger::setLogFile($this->logDirectory . '/daemon.log');
        $client = $this->createStub(WorkerDaemonClient::class);
        $client->method('isConnected')->willReturn(true);
        $client->method('send')->willReturnCallback(function (WorkerDTO $frame): void {
            $this->sent[] = $frame;
        });
        $this->manager = new PageOwnedSignalTestWorkerManager($client);
    }

    /** Releases process-global routing and logging state after each delivery. */
    protected function tearDown(): void
    {
        ExecutionContext::clear();
        Hilos::$sr = null;
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);

        parent::tearDown();
    }

    public function testPageOwnedSignalReachesOnlyThePageWithoutAnAgentError(): void
    {
        $data = new AgentSignalData(new SignalData(['message' => 'page answer']));

        $this->deliver(PageOwnedSignalTestPage::SIGNAL, $data);

        $page = $this->manager->pageFactory->getPage(PageOwnedSignalTestPage::PAGE);
        $this->assertInstanceOf(PageOwnedSignalTestPage::class, $page);
        $this->assertSame(1, $page->signalCalls);
        $this->assertSame($data, $page->signalData);
        $errorLog = $this->logDirectory . '/agent-' . PageOwnedSignalTestAgent::AGENT_TYPE . '.error.log';
        if (is_file($errorLog)) {
            $content = file_get_contents($errorLog);
            $this->assertSame('', $content, "Agent error log {$errorLog}:\n{$content}");
        }
        $this->assertSame(0, $this->manager->agent->signalCalls);
    }

    public function testUnknownSignalStillLogsTheAgentRefusal(): void
    {
        $this->deliver('unknown_signal', new AgentSignalData(new SignalData()));

        $this->assertSame(1, $this->manager->agent->signalCalls);
        $page = $this->manager->pageFactory->getPage(PageOwnedSignalTestPage::PAGE);
        $this->assertInstanceOf(PageOwnedSignalTestPage::class, $page);
        $this->assertSame(0, $page->signalCalls);
        $errorLog = $this->logDirectory . '/agent-' . PageOwnedSignalTestAgent::AGENT_TYPE . '.error.log';
        $this->assertFileExists($errorLog);
        $content = file_get_contents($errorLog);
        $this->assertNotFalse($content);
        $this->assertStringContainsString('Agent signal handler failed: Unknown agent signal: unknown_signal', $content);
    }

    public function testAgentOwnedSignalStillReachesTheAgentOnce(): void
    {
        $this->deliver(PageOwnedSignalTestAgent::SIGNAL, new AgentSignalData(new SignalData()));

        $this->assertSame(1, $this->manager->agent->signalCalls);
        $this->assertSame([PageOwnedSignalTestAgent::SIGNAL], $this->manager->agent->handledNames);
        $page = $this->manager->pageFactory->getPage(PageOwnedSignalTestPage::PAGE);
        $this->assertInstanceOf(PageOwnedSignalTestPage::class, $page);
        $this->assertSame(0, $page->signalCalls);
    }

    public function testAgentAndPageEachReportDoneEvenWhenTheHandlerFinishesAfterItsDeadline(): void
    {
        $this->manager->agent->onHandled = function (): void {
            $this->manager->nowMs = 1200;
        };
        $payload = new AgentSignalData(new SignalData());
        $this->deliver(PageOwnedSignalTestAgent::SIGNAL, $payload, 11, 1100);
        $this->deliver(PageOwnedSignalTestPage::SIGNAL, $payload, 12, 1300);
        $this->deliver(PageOwnedSignalTestPage::SIGNAL, $payload);
        self::assertSame([], $this->sent);
        $this->dispatch();

        self::assertEquals([
            new WorkerAgentSignalOutcomeDTO(11, DeliveryOutcome::Done),
            new WorkerAgentSignalOutcomeDTO(12, DeliveryOutcome::Done),
        ], $this->sent);
        self::assertSame(1, $this->manager->agent->signalCalls);
        self::assertSame(2, $this->manager->pageFactory->getPage(PageOwnedSignalTestPage::PAGE)->signalCalls);
    }

    public function testAgentWithoutAPageRouterReportsItsActualHandlerOutcome(): void
    {
        $this->manager->servesPages = false;
        $payload = new AgentSignalData(new SignalData());
        $this->deliver(PageOwnedSignalTestAgent::SIGNAL, $payload, 15, 1100);
        $this->deliver('unknown_signal', $payload, 16, 1100);
        $this->dispatch();

        self::assertSame(2, $this->manager->agent->signalCalls);
        self::assertEquals([
            new WorkerAgentSignalOutcomeDTO(15, DeliveryOutcome::Done),
            new WorkerAgentSignalOutcomeDTO(16, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed),
        ], $this->sent);
        $log = file_get_contents($this->logDirectory . '/agent-' . PageOwnedSignalTestAgent::AGENT_TYPE . '.error.log');
        self::assertStringContainsString('Unknown agent signal: unknown_signal', $log);
    }

    public function testAnExceptionLoggedByTheAgentRouteRefusesTheDelivery(): void
    {
        $this->deliver('unknown_signal', new AgentSignalData(new SignalData()), 21, 1100);
        $this->dispatch();
        self::assertEquals([new WorkerAgentSignalOutcomeDTO(21, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $this->sent);
    }

    public function testAnUnwrappedAgentSignalRefusesTheDelivery(): void
    {
        $this->deliver(PageOwnedSignalTestAgent::SIGNAL, new SignalData(), 22, 1100);
        $this->dispatch();

        self::assertEquals([new WorkerAgentSignalOutcomeDTO(22, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)], $this->sent);
        self::assertSame(0, $this->manager->agent->signalCalls);
    }

    public function testCustomTriggerRowsEnterTheOwnerContextWithoutAPageRouter(): void
    {
        $this->manager->servesPages = false;
        $previousDb = Hilos::$db;
        $db = $this->createMock(HilosDbContext::class);
        $db->expects(self::once())->method('getObjectCollection')->with(PageOwnedSignalTestAgent::COLLECTION)
            ->willReturnCallback(static function (): ?Objects {
                self::assertSame(PageOwnedSignalTestAgent::AGENT_TYPE, ExecutionContext::currentAgentId());
                return null;
            });
        Hilos::$db = $db;
        try {
            $rows = new CustomTriggerRowsSignalData(PageOwnedSignalTestAgent::COLLECTION, ['recount'], [], [[7]], []);
            $this->deliver(
                HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS,
                new AgentSignalData(new SignalData($rows->toArray())),
                17,
                1100,
            );
            $this->dispatch();

            self::assertSame(0, $this->manager->agent->signalCalls);
            self::assertEquals([new WorkerAgentSignalOutcomeDTO(17, DeliveryOutcome::Done)], $this->sent);
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    public function testAFrameworkRereadFailureRefusesTheDelivery(): void
    {
        $previousDb = Hilos::$db;
        $db = $this->createMock(HilosDbContext::class);
        $failure = new DatabaseException('fixture reread failed');
        $db->expects(self::once())->method('getObjectCollection')->with(PageOwnedSignalTestAgent::COLLECTION)->willThrowException($failure);
        Hilos::$db = $db;
        try {
            $rows = new CustomTriggerRowsSignalData(PageOwnedSignalTestAgent::COLLECTION, ['recount'], [], [[7]], []);
            try {
                $this->deliver(HilosSignalConstants::CHANGE_LOG_CUSTOM_TRIGGER_ROWS, new AgentSignalData($rows), 18, 1100);
                self::fail('The reread failure must reach worker containment');
            } catch (DatabaseException $actual) {
                self::assertSame($failure, $actual);
            }
            $this->dispatch();

            self::assertSame(0, $this->manager->agent->signalCalls);
            self::assertEquals(
                [new WorkerAgentSignalOutcomeDTO(18, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed)],
                $this->sent,
            );
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    public function testAnAnsweredPageExceptionRefusesTheDeliveryAndKeepsTheActionReply(): void
    {
        $action = $this->createStub(ActionErrorSignalDataInterface::class);
        $action->method('getAcceptKey')->willReturn('page-tab');
        $action->method('getActionErrorName')->willReturn('edit');
        $this->deliver(PageOwnedSignalTestPage::SIGNAL, new AgentSignalData($action), 31, 1100);
        $this->dispatch();

        self::assertCount(2, $this->sent);
        self::assertInstanceOf(WorkerAgentMessageDTO::class, $this->sent[0]);
        $reply = $this->sent[0]->signal;
        self::assertSame(SignalConstants::ACTION_ERROR, $reply->signalName->getName());
        self::assertSame('page-tab', $reply->data->targetAcceptKey);
        self::assertSame('edit', $reply->data->data->action);
        self::assertSame('The edit was declined', $reply->data->data->reason);
        self::assertEquals(new WorkerAgentSignalOutcomeDTO(31, DeliveryOutcome::Refused, DeliveryRefusalReason::HandlerFailed), $this->sent[1]);
        self::assertSame(0, $this->manager->agent->signalCalls);
    }

    public function testAStoppedAgentRefusesTheDelivery(): void
    {
        $this->deliver(PageOwnedSignalTestAgent::SIGNAL, new AgentSignalData(new SignalData()), 41, 1100, 'former-agent');
        $this->dispatch();
        self::assertEquals([new WorkerAgentSignalOutcomeDTO(41, DeliveryOutcome::Refused, DeliveryRefusalReason::AgentStopped)], $this->sent);
    }

    public function testAnExpiredFrameSkipsItsHandler(): void
    {
        $this->deliver(PageOwnedSignalTestAgent::SIGNAL, new AgentSignalData(new SignalData()), 51, 999);
        $this->dispatch();
        self::assertEquals([new WorkerAgentSignalOutcomeDTO(51, DeliveryOutcome::Expired)], $this->sent);
        self::assertSame(0, $this->manager->agent->signalCalls);
    }

    /** Dispatch twice so an outcome left in the queue would be observed twice. */
    private function dispatch(): void
    {
        $dispatch = new ReflectionMethod(WorkerManager::class, 'dispatchSignals');
        $dispatch->invoke($this->manager);
        $dispatch->invoke($this->manager);
    }

    /**
     * @param string $name Agent-signal name
     * @param SignalDataInterface $data Payload passed to the worker in the daemon envelope
     * @param ?int $deliveryId Identifier when the daemon expects an outcome
     * @param ?int $deadlineAtMs Deadline on the fixture clock
     * @param string $agentId Addressed agent
     */
    private function deliver(
        string $name,
        SignalDataInterface $data,
        ?int $deliveryId = null,
        ?int $deadlineAtMs = null,
        string $agentId = PageOwnedSignalTestAgent::AGENT_TYPE,
    ): void {
        $this->manager->handleDaemonMessage(new DaemonAgentMessageDTO($agentId, new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'unit_sender'),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName($name),
            $data,
        ), deliveryId: $deliveryId, deadlineAtMs: $deadlineAtMs));
    }
}

final class PageOwnedSignalTestWorkerManager extends WorkerManager
{
    public readonly PageOwnedSignalTestAgent $agent;
    public readonly PageOwnedSignalTestPageFactory $pageFactory;

    public int $nowMs = 1000;
    public bool $servesPages = true;

    /** @param WorkerDaemonClient $client Daemon link recording the worker's frames */
    public function __construct(WorkerDaemonClient $client)
    {
        parent::__construct(1);
        $this->daemonClient = $client;
        $this->agent = new PageOwnedSignalTestAgent();
        $this->pageFactory = new PageOwnedSignalTestPageFactory($this->agent);
        $this->agentManager->addAgent(PageOwnedSignalTestAgent::AGENT_TYPE, $this->agent);
    }

    protected function agentSignalTimeMs(): int
    {
        return $this->nowMs;
    }

    /** @return SignalRouter Router with no agent payload DTO declarations */
    protected function createSignalRouter(): SignalRouter
    {
        return new SignalRouter();
    }

    /** @return AgentManager Agent manager populated by the fixture constructor */
    protected function createAgentManager(): AgentManager
    {
        return new PageOwnedSignalTestAgentManager();
    }

    /**
     * @param AgentInterface $agent Serving agent, already bound to the fixture factory
     * @return PageSignalRouter Router declaring one page-owned agent-signal name
     */
    protected function createPageSignalRouter(AgentInterface $agent): PageSignalRouter
    {
        if (!$this->servesPages) {
            return parent::createPageSignalRouter($agent);
        }
        return new PageSignalRouter(
            $this->pageFactory,
            new ActionRouteConfig(),
            new SignalRouteConfig([
                SignalTypeConstants::AGENT_SIGNAL => [
                    PageOwnedSignalTestPage::SIGNAL => PageOwnedSignalTestPage::PAGE,
                ],
            ]),
        );
    }
}

final class PageOwnedSignalTestAgentManager extends AgentManager
{
    /**
     * @param string $agentType Fixture agent type
     * @param ?string $agentIndex Unused instance index
     * @return AgentInterface Strict fixture agent
     */
    protected function createAgent(string $agentType, ?string $agentIndex): AgentInterface
    {
        return new PageOwnedSignalTestAgent();
    }
}

final class PageOwnedSignalTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'unit_page_owned_signal';
    public const string SIGNAL = 'agent_owned_signal';
    public const string COLLECTION = 'unit_trigger_rows';
    public const array OWNS_DB = [self::COLLECTION => [TruthSourceOperation::Update]];

    public int $signalCalls = 0;

    /** @var ?Closure(): void Work performed before the handler returns */
    public ?Closure $onHandled = null;

    /** @var list<string> Names accepted by this agent */
    public array $handledNames = [];

    /** The fixture owns no resources to release. */
    public function onStop(): void
    {
    }

    /**
     * Counts every handler entry and refuses every name except the agent's own.
     *
     * @param AgentSignalData $data Wrapped payload, unused
     * @param string $sender Full sender address, unused
     * @param string $name Signal name
     * @throws AgentUnknownSignalException When a signal belongs to somebody else
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        $this->signalCalls++;
        switch ($name) {
            case self::SIGNAL:
                $this->handledNames[] = $name;
                if ($this->onHandled !== null) {
                    ($this->onHandled)();
                }
                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }
}

final class PageOwnedSignalTestPage extends AbstractPage
{
    public const string PAGE = 'page_owned_signal';
    public const string SIGNAL = 'page_owned_answer';

    public int $signalCalls = 0;
    public ?AgentSignalData $signalData = null;

    /**
     * @param AgentSignalData $data Wrapped page answer
     * @param string $sender Full sender address, unused
     * @param string $name Signal name
     * @throws AgentUnknownSignalException When the page receives an undeclared name
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case self::SIGNAL:
                $this->signalCalls++;
                $this->signalData = $data;
                if ($data->data instanceof ActionErrorSignalDataInterface) {
                    throw new ValidationException('The edit was declined');
                }
                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }
}

/** @extends AbstractPageFactory<PageOwnedSignalTestAgent> */
final class PageOwnedSignalTestPageFactory extends AbstractPageFactory
{
    /**
     * @param string $pageName Requested page name
     * @return bool Whether the fixture page exists
     */
    public function hasPage(string $pageName): bool
    {
        return $pageName === PageOwnedSignalTestPage::PAGE;
    }

    /**
     * @param string $pageName Requested page name
     * @return AbstractPage Fixture page
     * @throws PageNotFoundException When a different page is requested
     */
    protected function createPage(string $pageName): AbstractPage
    {
        if ($pageName === PageOwnedSignalTestPage::PAGE) {
            return new PageOwnedSignalTestPage($this->agent);
        }

        throw new PageNotFoundException($pageName);
    }
}
