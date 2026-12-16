<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Log\DTO\LogsFollowStopSignalData;
use Hilos\Log\DTO\LogsLinesAppendedSignalData;
use Hilos\Log\LogStoreAgent;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\LogsRuntimeFixture;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/HilosLogsSubscriptionWireTest.php';
require_once __DIR__ . '/LogsViewPageReadLinesTest.php';

/** The viewer's registered actions from socket input to page dispatch and the file owner's queue. */
final class HilosLogViewerActionsWireTest extends TestCase
{
    use LogsRuntimeFixture;

    private const string READER = 'log-viewer-wire';
    private const string STREAM = 'worker-0.log';
    private const array FOLLOW = ['nodeId' => 'node-1', 'stream' => self::STREAM, 'level' => null, 'substring' => null];
    private const array READ = self::FOLLOW + ['source' => 'live', 'batchTimestamp' => null, 'cursor' => null, 'fileId' => null];

    private HilosPageFactory $pages;
    private PageSignalRouter $router;
    private LogStoreAgent $owner;
    private string $dir;
    private string|false $previousFile;
    private ?EnvAccessor $previousEnv;
    private ?BrowserContext $previousBrowser;
    private ?SignalRouter $previousRouter;

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        $this->previousFile = getenv(EnvConstants::DAEMON_LOG_FILE->name);
        $this->previousBrowser = Hilos::$browser;
        $this->previousRouter = Hilos::$sr;
        $this->dir = sys_get_temp_dir() . '/log-viewer-wire-' . uniqid();
        mkdir($this->dir);
        file_put_contents($this->dir . '/' . self::STREAM, "[2026-08-01T00:00:00.000Z] first entry\n");
        Logger::setLogFile($this->dir . '/daemon.log');
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->dir . '/daemon.log');
        Hilos::$env = new EnvAccessor();
        Hilos::$browser = new IdentityTestBrowser(userId: 7, admin: true);
        Hilos::$sr = new SignalRouter();
        $this->mountLogsRuntime();
        $this->publishLogNode('node-1', 'Archive');
        $this->publishLogNode('node-2', 'Worker');
        $this->pages = new HilosPageFactory(new LogsViewTestAgent(), LogsWireApp::class);
        $this->router = new PageSignalRouter($this->pages, new ActionRouteConfig(LogsWireApp::getPageActionRoutes()));
        $this->owner = new LogStoreAgent();
    }

    protected function tearDown(): void
    {
        $this->pages->getPage(LogsWireView::PAGE)->onUnsubscribe(self::READER);
        $this->restoreLogsRuntime();
        Hilos::$sr = $this->previousRouter;
        Hilos::$browser = $this->previousBrowser;
        Hilos::$env = $this->previousEnv;
        $key = EnvConstants::DAEMON_LOG_FILE->name;
        putenv($this->previousFile === false ? $key : $key . '=' . $this->previousFile);
        Logger::resetLogFile();
        foreach (glob($this->dir . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testReadLinesWireContract(): void
    {
        $this->proveTracked(
            'action/logs_read_lines.json',
            HilosSignalConstants::LOGS_READ_LINES,
            HilosSignalConstants::LOGS_AGENT_READ_LINES,
            self::READ,
            'read',
        );
    }

    public function testFollowStartWireContract(): void
    {
        $this->proveTracked(
            'action/logs_follow_start.json',
            HilosSignalConstants::LOGS_FOLLOW_START,
            HilosSignalConstants::LOGS_AGENT_FOLLOW_START,
            self::FOLLOW,
            'started',
        );
    }

    public function testFollowStopWireContract(): void
    {
        WireContract::read('action/logs_follow_stop.json')->prove([
            'request' => function (WireContractCase $case): void {
                // The page has already recorded a follow on another node when this stop arrives.
                $this->dispatch(HilosSignalConstants::LOGS_FOLLOW_START, ['nodeId' => 'node-2'] + self::FOLLOW);
                $this->deliverToOwner(HilosSignalConstants::LOGS_AGENT_FOLLOW_START);
                $this->browserSignal(SignalConstants::ACTION_SUCCESS);

                $this->receive($case, HilosSignalConstants::LOGS_FOLLOW_STOP, ['nodeId' => 'node-1'], null);
                $stop = $this->deliverToOwner(HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP);
                self::assertEquals(new LogsFollowStopSignalData('node-2', self::READER), $stop->data);
                $frame = $this->browserSignal(HilosSignalConstants::LOGS_LINES_APPENDED);
                self::assertEquals(LogsLinesAppendedSignalData::stopped('1'), $frame->data->data);
                // Neither the page nor the owner retains the follow.
                $this->receive($case, HilosSignalConstants::LOGS_FOLLOW_STOP, ['nodeId' => 'node-1'], null);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
                $this->owner->onSignalAgent($stop, 'agent', HilosSignalConstants::LOGS_AGENT_FOLLOW_STOP);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            },
        ]);
    }

    /**
     * @param string $file Contract address
     * @param string $action Tracked viewer action
     * @param string $forward Handover to the file owner
     * @param array<string, mixed> $data Inputs chosen at the viewer
     * @param string $success Name of the successful reply case
     */
    private function proveTracked(string $file, string $action, string $forward, array $data, string $success): void
    {
        WireContract::read($file)->prove([
            'request' => function (WireContractCase $case) use ($action, $forward, $data): void {
                $this->receive($case, $action, $data, '1');
                $this->deliverToOwner($forward);
                $this->browserSignal(SignalConstants::ACTION_SUCCESS);
            },
            $success => function (WireContractCase $case) use ($action, $forward, $data): void {
                $this->dispatch($action, $data);
                $this->deliverToOwner($forward);
                $signal = $this->browserSignal(SignalConstants::ACTION_SUCCESS);
                $stat = stat($this->dir . '/' . self::STREAM);
                self::assertSame($stat['dev'] . ':' . $stat['ino'], $signal->data->data->reply['fileId']);
                $case->assertSent(WireContractServer::frame($signal));
            },
            'refused' => function (WireContractCase $case) use ($action, $data): void {
                $this->setNodeOnline(false);
                try {
                    $this->dispatch($action, $data);
                    $case->assertSent(WireContractServer::frame($this->browserSignal(SignalConstants::ACTION_ERROR)));
                } finally {
                    $this->setNodeOnline(true);
                }
            },
        ]);
    }

    /**
     * Take the roster update off the queue before checking the action's own messages.
     *
     * @param bool $online Node availability at dispatch
     */
    private function setNodeOnline(bool $online): void
    {
        $this->publishLogNode('node-1', 'Archive', $online);
        self::assertSame(SignalConstants::RT_SYNC_UPDATED, Hilos::$sr->getNextQueuedSignal()?->signalName->getName());
    }

    /**
     * @param string $action Registered action name
     * @param array<string, mixed> $data Inputs to the page action
     */
    private function dispatch(string $action, array $data): void
    {
        $this->router->dispatchAction(new WebSocketActionSignalDTO(self::READER, $action, $data, '1'), 'websocket');
    }

    /**
     * @param WireContractCase $case Request from the browser
     * @param string $action Expected action name
     * @param array<string, mixed> $expected Payload expected independently of the browser sample
     * @param ?string $requestId Expected correlation id, absent on a stop
     */
    private function receive(WireContractCase $case, string $action, array $expected, ?string $requestId): void
    {
        $client = WebSocketClientTestProbe::createSocketless();
        $client->acceptKey = self::READER;
        $client->acceptedActions = array_keys(LogsWireView::ACTIONS);
        $client->acceptJson($case->json());
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame($action, $signal->data->action);
        self::assertSame(self::READER, $signal->data->acceptKey);
        self::assertSame($requestId, $signal->data->requestId);
        $actual = $signal->data->data;
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
        $this->router->dispatchAction($signal->data, 'websocket');
    }

    /**
     * @param string $name Expected handover signal
     * @return AgentSignalData Message delivered to the file owner
     */
    private function deliverToOwner(string $name): AgentSignalData
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        $this->owner->onSignalAgent($signal->data, 'agent', $name);

        return $signal->data;
    }

    /**
     * @param string $name Expected signal for the viewer
     * @return SignalDTO Queued server answer
     */
    private function browserSignal(string $name): SignalDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::READER, $signal->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal;
    }
}
