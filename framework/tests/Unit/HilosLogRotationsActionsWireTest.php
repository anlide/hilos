<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\LogRotationConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Log\DTO\LogsTakeoutConfirmSignalData;
use Hilos\Log\DTO\LogsTakeoutUndoSignalData;
use Hilos\Log\LogBatchTakeoutMarker;
use Hilos\Log\LogStoreAgent;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\LogsRuntimeFixture;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HilosLogsSubscriptionWireTest.php';

/** Rotations actions across the socket, the page dispatcher and the owner of the archived batch. */
final class HilosLogRotationsActionsWireTest extends TestCase
{
    use LogsRuntimeFixture;

    private const string READER = 'rotations-wire';
    private const int BATCH = 1_800_000_000;
    private const int TAKEN_AT = 1_800_000_060;
    private const array DATA = ['nodeId' => 'node-1', 'batchTimestamp' => 1_800_000_000_000];

    private string $dir;
    private string $batch;
    private string|false $previousFile;
    private ?EnvAccessor $previousEnv;
    private ?BrowserContext $previousBrowser;
    private ?SignalRouter $previousRouter;
    private LogStoreAgent $owner;
    private PageSignalRouter $router;

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousFile = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        $this->previousBrowser = Hilos::$browser;
        $this->previousRouter = Hilos::$sr;
        $this->dir = sys_get_temp_dir() . '/rotations-wire-' . uniqid();
        mkdir($this->dir);
        $this->batch = $this->dir . '/' . LogRotationConstants::LOG_ARCHIVE_SUBDIR_NAME
            . '/' . gmdate(LogRotationConstants::TIMESTAMP_FORMAT, self::BATCH);
        Logger::setLogFile($this->dir . '/daemon.log');
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->dir . '/daemon.log');
        Hilos::$env = new EnvAccessor();
        Hilos::$browser = new IdentityTestBrowser(userId: 7, admin: true);
        $this->mountLogsRuntime();
        Hilos::$sr = new SignalRouter();
        $this->publishLogNode('node-1', 'Archive');
        $this->owner = new LogStoreAgent();
        $this->owner->onStart();
        while (Hilos::$sr->getNextQueuedSignal() !== null) {
            // The roster and the owner's initial index precede the action.
        }
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(HilosAgentType::HILOS_LOGS);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_LOGS));
        $pages = new HilosPageFactory($agent, LogsWireApp::class);
        $this->router = new PageSignalRouter($pages, new ActionRouteConfig(LogsWireApp::getPageActionRoutes()));
    }

    protected function tearDown(): void
    {
        $this->restoreLogsRuntime();
        Hilos::$browser = $this->previousBrowser;
        Hilos::$sr = $this->previousRouter;
        Hilos::$env = $this->previousEnv;
        $key = EnvConstants::DAEMON_LOG_FILE->name;
        putenv($this->previousFile === false ? $key : $key . '=' . $this->previousFile);
        Logger::resetLogFile();
        FixtureCleanup::removeTree($this->dir);
        parent::tearDown();
    }

    public function testTakeoutConfirmWireContract(): void
    {
        $this->proveTakeout(
            'action/logs_takeout_confirm.json',
            'confirmed',
            HilosSignalConstants::LOGS_AGENT_TAKEOUT_CONFIRM,
            new LogsTakeoutConfirmSignalData('node-1', self::BATCH, self::READER, HilosSignalConstants::LOGS_TAKEOUT_CONFIRM, '1', 7),
        );
    }

    public function testTakeoutUndoWireContract(): void
    {
        $this->proveTakeout(
            'action/logs_takeout_undo.json',
            'withdrawn',
            HilosSignalConstants::LOGS_AGENT_TAKEOUT_UNDO,
            new LogsTakeoutUndoSignalData('node-1', self::BATCH, self::READER, HilosSignalConstants::LOGS_TAKEOUT_UNDO, '1'),
        );
    }

    /**
     * @param string $file Contract address
     * @param string $success Name of the successful case
     * @param string $forward Name of the handover to the file owner
     * @param LogsTakeoutConfirmSignalData|LogsTakeoutUndoSignalData $expected Expected handover after the socket receives the sample
     */
    private function proveTakeout(
        string $file,
        string $success,
        string $forward,
        LogsTakeoutConfirmSignalData|LogsTakeoutUndoSignalData $expected,
    ): void {
        WireContract::read($file)->prove([
            'request' => function (WireContractCase $case) use ($forward, $expected): void {
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = self::READER;
                $client->acceptedActions = array_keys(LogsWireRotations::ACTIONS);
                $client->acceptJson($case->json());
                $request = Hilos::$sr->getNextQueuedSignal()?->data;
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
                $handover = $this->dispatch($request, $forward);
                self::assertEquals($expected, $handover->data);
            },
            $success => function (WireContractCase $case) use ($forward, $expected): void {
                mkdir($this->batch, 0755, true);
                // A second confirmation must return the exact stamp already on disk.
                LogBatchTakeoutMarker::write($this->batch, self::TAKEN_AT, 7);
                try {
                    $this->assertOwnerReply($case, $expected->action, $forward, SignalConstants::ACTION_SUCCESS);
                    self::assertSame(
                        $expected instanceof LogsTakeoutConfirmSignalData ? self::TAKEN_AT : null,
                        LogBatchTakeoutMarker::read($this->batch),
                    );
                } finally {
                    FixtureCleanup::removeTree($this->batch);
                }
            },
            'refused' => function (WireContractCase $case) use ($forward, $expected): void {
                self::assertDirectoryDoesNotExist($this->batch);
                $this->assertOwnerReply($case, $expected->action, $forward, SignalConstants::ACTION_ERROR);
            },
        ]);
    }

    /**
     * @param WebSocketActionSignalDTO $request Incoming action
     * @param string $forward Expected handover name
     * @return AgentSignalData Actual handover with the owner's reply address
     */
    private function dispatch(WebSocketActionSignalDTO $request, string $forward): AgentSignalData
    {
        $this->router->dispatchAction($request, 'websocket');
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertSame($forward, $signal?->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal->data;
    }

    /**
     * @param WireContractCase $case Expected server frame
     * @param string $action Action dispatched by the rotations page
     * @param string $forward Name of the handover to the file owner
     * @param string $reply Expected browser signal
     */
    private function assertOwnerReply(WireContractCase $case, string $action, string $forward, string $reply): void
    {
        $handover = $this->dispatch(new WebSocketActionSignalDTO(self::READER, $action, self::DATA, '1'), $forward);
        $this->owner->onSignalAgent($handover, 'agent', $forward);
        do {
            // A marker change also publishes the node's index.
            $signal = Hilos::$sr->getNextQueuedSignal();
        } while ($signal?->signalName->getName() === HilosSignalConstants::LOGS_NODE_INDEX_REPORT);
        self::assertSame($reply, $signal?->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::READER, $signal->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($signal));
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }
}
