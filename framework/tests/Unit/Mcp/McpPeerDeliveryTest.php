<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\API\Router\HttpRouter;
use Hilos\Cluster\AgentSignalSink;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerHttpReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\Request\PeerRequestOutcome;
use Hilos\Cluster\Peer\Request\PeerRequestReply;
use Hilos\Cluster\Placement\AgentLocation;
use Hilos\Cluster\WorkerPlacement;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\Destination\RemoteAgentDestination;
use Hilos\Core\Router\Destination\RemoteHttpReplyDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\Transport\PlainSocketTransport;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureExecutor;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureNoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureQuoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliverySiteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryWorker;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerNetwork;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerPipe;
use Hilos\Tests\Unit\Cluster\Peer\ScriptedPeerTransport;
use Hilos\Tests\Unit\Socket\WebSocket\DeliveryTestManager;
use Hilos\Utils\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Socket;

/**
 * A client connected to node a is answered by the Site MCP server on node b, whose executors run on node a.
 *
 * Real peer servers exchange the frames, over connections the test holds and cuts between two of them: a
 * stand's tick is wider than that window. Each agent has a worker of its own. The test does the masters'
 * part between a worker and the peer server, with the destinations of the real router. The nodes share one
 * analytics collector, so each fact is kept beside the cluster context it was reported in.
 */
final class McpPeerDeliveryTest extends TestCase
{
    /** Node of each agent */
    private const array NODES = [
        HilosAgentType::HILOS_SITE_MCP => 'b',
        McpDeliveryFixtureQuoteAgent::AGENT_TYPE => 'a',
        McpDeliveryFixtureNoteAgent::AGENT_TYPE => 'a',
    ];

    private const int PERSON_ID = 7;
    private const string QUOTE_CLIENT = 'Example';
    private const string NOTE_CLIENT = 'Another';

    private ScriptedPeerNetwork $network;

    private ScriptedPeerPipe $pipe;

    /** HTTP server of node a */
    private HttpServer $http;

    /** @var array<string, McpDeliveryWorker> Worker of each agent */
    private array $workers = [];

    /** @var array<string, SignalRouter> Router of each worker */
    private array $routers = [];

    /** @var array<string, list<string>> Lines each worker wrote and its master has not taken yet */
    private array $written = [];

    /** @var list<PeerRequestReply> Answers owed to the other node; the first one belongs to delivery number 1 */
    private array $owed = [];

    /** @var list<array<string, mixed>> Fields of the facts analytics received */
    private array $facts = [];

    /** @var list<?ClusterContext> Cluster context each of those facts was reported in */
    private array $reporters = [];

    private string $logDirectory;

    /** @var class-string<Hilos> */
    private string $previousApp;

    private ?HilosDbContext $previousDb = null;

    private ?AnalyticsCollector $previousCollector = null;

    private string|false $previousOrigins = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousDb = Hilos::$db;
        Hilos::$db = null;
        $this->previousCollector = Hilos::$ac;
        Hilos::$ac = new AnalyticsCollector(function (AnalyticsMcpCall $call): void {
            $this->facts[] = (array)$call;
            $this->reporters[] = Hilos::$cluster;
        });
        McpDeliveryFixtureHilos::initBrowser(new McpRightsBrowser([]));
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://example.org');
        $this->logDirectory = sys_get_temp_dir() . '/hilos-mcp-peer-' . bin2hex(random_bytes(8));
        mkdir($this->logDirectory);
        Logger::setLogFile($this->logDirectory . '/node.log');

        $this->network = new ScriptedPeerNetwork();
        foreach (['a', 'b'] as $node) {
            $this->network->addNode($node, router: new TestProjectSignalRouter(McpDeliveryFixtureHilos::class));
            $this->network->within($node, fn () => $this->join($node));
        }
        $this->http = new HttpServer('127.0.0.1', 0);
        $this->network->within('a', static fn () => Hilos::$cluster->registerClientSignalSink(new DeliveryTestManager()));
        foreach (self::NODES as $agentType => $node) {
            $this->network->within($node, function () use ($agentType): void {
                $this->workers[$agentType] = new McpDeliveryWorker($agentType);
                $this->routers[$agentType] = Hilos::$sr;
                $this->written[$agentType] = [];
            });
        }
        $site = $this->site();
        $site->caller = McpCaller::person(McpAddress::SITE, self::PERSON_ID);
        $site->nowMs = 0;
        $site->resetSentSignals(1);
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
    }

    protected function tearDown(): void
    {
        $this->network->close();
        ExecutionContext::clear();
        Logger::resetLogFile();
        foreach (glob($this->logDirectory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->logDirectory);
        $this->previousOrigins === false
            ? putenv(EnvConstants::HILOS_ORIGINS->name)
            : putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);
        Hilos::resetBrowser();
        Hilos::$db = $this->previousDb;
        Hilos::$ac = $this->previousCollector;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        parent::tearDown();
    }

    public function testTwoCallsAnsweredInReverseOrderReturnToTheirOwnSockets(): void
    {
        $quote = $this->askQuote(7);
        $note = $this->askNoteChange('7');
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        self::assertSame([1, 1], $this->entries());
        $this->assertReported([]);

        $this->carry(McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        self::assertSame(self::response('"7"', self::noteResult()), $note->received());
        self::assertSame('', $quote->received());
        $this->assertReported([self::noteFact()]);

        $this->carry(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        self::assertSame(
            self::response('7', self::executed(McpDeliveryFixtureQuoteAgent::AGENT_TYPE, 'fixture_quote', '{"amount":12.5}')),
            $quote->received(),
        );
        self::assertSame('', $note->received());
        $this->assertReported([self::noteFact(), self::quoteFact(AnalyticsMcpOutcome::OK)]);

        self::assertSame(['http_request', 'http_request', 'hilos_site_mcp_reply', 'hilos_site_mcp_reply'], $this->signalsFrom('a'));
        self::assertSame(['hilos_mcp_operation', 'hilos_mcp_operation', 'http_reply', 'http_reply'], $this->signalsFrom('b'));
        self::assertSame([HttpConstants::HTTP_OK, HttpConstants::HTTP_OK], $this->accountedStatuses());
    }

    /** @return iterable<string, array{?string, string, int}> Node whose frames stay on the link, status for the client, executions */
    public static function cuts(): iterable
    {
        yield 'before the link took the call' => [null, 'not_delivered', 0];
        yield 'with the call on the link' => ['b', 'unknown', 0];
        yield 'after the call ran' => ['a', 'unknown', 1];
    }

    /**
     * @param ?string $held Node whose frames are lost with the link, or null when the link is gone before the call
     * @param string $status Status the client gets
     * @param int $executions How many times the operation runs
     */
    #[DataProvider('cuts')]
    public function testACutEndsTheCallOnceAndNothingIsSentAgain(?string $held, string $status, int $executions): void
    {
        $client = $this->askQuote(1);
        if ($held === null) {
            $this->cut();
        } else {
            $this->pipe->hold($held);
        }
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        $this->carry(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $this->cut();
        self::assertSame([$executions, 0], $this->entries());
        self::assertSame([], $this->written[HilosAgentType::HILOS_SITE_MCP], 'the link may still come back');
        $this->assertReported([]);

        $this->network->outlast('b', 'a');
        $this->network->outlast('a', 'b');
        $this->pipe = $this->network->link('a', 'b');
        $this->network->run();
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        self::assertSame(
            self::response('1', '{"status":"' . $status . '","outcome":null,"errors":[],"value":null}'),
            $client->received(),
        );
        $this->assertReported([self::quoteFact(AnalyticsMcpOutcome::ERROR)]);

        $this->site()->nowMs = 60_000;
        $this->inWorker(HilosAgentType::HILOS_SITE_MCP, function (McpDeliveryWorker $worker): array {
            $this->site()->onTick();

            return $worker->flush();
        });
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        $this->carry(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        self::assertSame(['http_reply'], $this->signalsFrom('b'));
        self::assertSame([], $this->signalsFrom('a'));
        self::assertSame([$executions, 0], $this->entries());
        self::assertSame('', $client->received());
        $this->assertReported([self::quoteFact(AnalyticsMcpOutcome::ERROR)]);
        self::assertSame([HttpConstants::HTTP_OK], $this->accountedStatuses());
    }

    public function testAClientThatLeftIsForgottenAtOnceAndTheOtherOneIsAnswered(): void
    {
        $leaving = $this->askQuote(1);
        $staying = $this->askNoteChange(2);

        $this->network->within('a', $leaving->connection->close(...));
        self::assertNull($this->http->heldRequestSource($leaving->correlationId));
        self::assertNotNull($this->http->heldRequestSource($staying->correlationId));
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        self::assertSame([1, 1], $this->entries(), 'nobody tells the server that a client left');
        $this->assertReported([]);

        $this->carry(McpDeliveryFixtureQuoteAgent::AGENT_TYPE);
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        self::assertStringEndsWith(
            "HTTP: reply to #{$leaving->correlationId} arrived with nobody holding it\n",
            file_get_contents($this->logDirectory . '/node.log'),
        );
        self::assertSame('', $staying->received());
        $this->assertReported([self::quoteFact(AnalyticsMcpOutcome::OK)]);

        $this->carry(McpDeliveryFixtureNoteAgent::AGENT_TYPE);
        $this->carry(HilosAgentType::HILOS_SITE_MCP);
        self::assertSame(self::response('2', self::noteResult()), $staying->received());
        $this->assertReported([self::quoteFact(AnalyticsMcpOutcome::OK), self::noteFact()]);
        self::assertSame([null, HttpConstants::HTTP_OK], $this->accountedStatuses());
    }

    /**
     * Registers what the peer server of a node asks its master for: where the agents run, and how to reach one here.
     *
     * @param string $node Node whose turn it is
     */
    private function join(string $node): void
    {
        $placement = $this->createStub(WorkerPlacement::class);
        $placement->method('locate')->willReturnCallback(static fn (string $agentType): AgentLocation => self::NODES[$agentType] === $node
            ? AgentLocation::here()
            : AgentLocation::onNode(self::NODES[$agentType]));
        Hilos::$cluster->registerWorkerPlacement($placement);

        $sink = $this->createStub(AgentSignalSink::class);
        $sink->method('deliverSignalToAgent')->willReturnCallback(
            function (string $agentType, ?string $index, SignalDTO $signal, bool $relay, bool $upload, ?PeerRequestReply $reply) use ($node): void {
                self::assertSame($node, self::NODES[$agentType]);
                $deliveryId = null;
                if ($reply !== null) {
                    $this->owed[] = $reply;
                    $deliveryId = count($this->owed);
                }
                $line = WorkerDaemonClient::encodeLine(new DaemonAgentMessageDTO(
                    $agentType,
                    $signal,
                    deliveryId: $deliveryId,
                    deadlineAtMs: $reply === null ? null : PHP_INT_MAX,
                ));
                $this->inWorker($agentType, static fn (McpDeliveryWorker $worker): array => $worker->receive($line));
            },
        );
        Hilos::$cluster->registerAgentSignalSink($sink);
    }

    /**
     * Lets a worker work in its own process state, inside the turn of its node.
     *
     * A report of a delivery goes back to the other node at once, and the signals wait for {@see carry()}.
     *
     * @param string $agentType Agent of that worker
     * @param callable(McpDeliveryWorker): list<string> $work Work and the lines the worker wrote for it
     */
    private function inWorker(string $agentType, callable $work): void
    {
        $lines = $this->network->within(self::NODES[$agentType], function () use ($agentType, $work): array {
            Hilos::$sr = $this->routers[$agentType];

            return $work($this->workers[$agentType]);
        });
        foreach ($lines as $line) {
            $message = WorkerDTO::factoryWorkerDTO($line);
            if ($message instanceof WorkerAgentSignalOutcomeDTO) {
                self::assertSame(DeliveryOutcome::Done, $message->outcome);
                $this->owed[$message->deliveryId - 1]->done();

                continue;
            }
            $this->written[$agentType][] = $line;
        }
    }

    /**
     * Takes what a worker wrote so far to the other node and lets the nodes exchange their frames.
     *
     * @param string $agentType Agent of that worker
     */
    private function carry(string $agentType): void
    {
        $lines = $this->written[$agentType];
        $this->written[$agentType] = [];
        foreach ($lines as $line) {
            $message = WorkerDTO::factoryWorkerDTO($line);
            self::assertInstanceOf(WorkerAgentMessageDTO::class, $message);
            $this->forward(self::NODES[$agentType], $message->signal, $message->sendId);
        }
        $this->network->run();
    }

    /**
     * Sends a signal to its only recipient, which is on the other node, and tells an agent how a failed send ended.
     *
     * @param string $node Node that sends
     * @param SignalDTO $signal Signal of an agent or of the master
     * @param ?int $sendId Number the sending agent knows the send by, or null when no agent sent it
     */
    private function forward(string $node, SignalDTO $signal, ?int $sendId = null): void
    {
        $this->network->within($node, function () use ($node, $signal, $sendId): void {
            $destinations = Hilos::$sr->getDestinations($signal);
            self::assertCount(1, $destinations);
            $recipient = $destinations[0];
            if ($recipient instanceof RemoteHttpReplyDestination) {
                self::assertTrue($this->network->server($node)->sendHttpReplyToNode($recipient->nodeId, $signal));

                return;
            }
            self::assertInstanceOf(RemoteAgentDestination::class, $recipient);
            $onOutcome = $sendId === null ? null : function (PeerRequestOutcome $outcome) use ($signal, $sendId, $recipient): void {
                if ($outcome->outcome === DeliveryOutcome::Done) {
                    return;
                }
                self::assertNull($outcome->reason);
                $sender = $signal->signalSource->getType();
                $line = WorkerDaemonClient::encodeLine(new DaemonAgentSignalOutcomeDTO(
                    $sender,
                    $signal->signalName->getName(),
                    $recipient->agentType,
                    $sendId,
                    $outcome->outcome,
                ));
                $this->inWorker($sender, static fn (McpDeliveryWorker $worker): array => $worker->receive($line));
            };
            self::assertTrue($this->network->server($node)->sendSignalToNode(
                $recipient->nodeId,
                $recipient->agentType,
                $recipient->agentIndex,
                $signal,
                onOutcome: $onOutcome,
            ));
        });
    }

    /** Cuts the link with everything still on it. */
    private function cut(): void
    {
        $this->pipe->cut();
        $this->network->run();
    }

    /** @param string|int $id JSON-RPC id of a client that asks for a price */
    private function askQuote(string|int $id): McpPeerTestClient
    {
        return $this->ask(McpDeliveryFixtureHilos::QUOTE, ['amount' => 12.5], $id, self::QUOTE_CLIENT);
    }

    /** @param string|int $id JSON-RPC id of a client that changes a note */
    private function askNoteChange(string|int $id): McpPeerTestClient
    {
        return $this->ask('run_change', [
            'operation' => McpDeliveryFixtureHilos::NOTE_CHANGE,
            'arguments' => ['id' => 3, 'text' => 'New'],
        ], $id, self::NOTE_CLIENT);
    }

    /**
     * Connects a client to node a, sends its POST and hands the parked request to the server's node.
     *
     * @param string $tool Tool the client names
     * @param array<string, mixed> $arguments Arguments it sends
     * @param string|int $id Its JSON-RPC id
     * @param string $client Name it gives itself
     */
    private function ask(string $tool, array $arguments, string|int $id, string $client): McpPeerTestClient
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        self::assertTrue(socket_set_nonblock($pair[1]));
        $call = SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, [
            'name' => $tool,
            'arguments' => $arguments,
            '_meta' => [...SiteMcpFixtureRequest::meta(), McpMetaKey::CLIENT_INFO => ['name' => $client, 'version' => '1.0']],
        ], $id);
        $headers = [
            HttpConstants::HEADER_HOST => 'example.org',
            HttpConstants::HEADER_CONTENT_LENGTH => (string)strlen($call->body),
        ] + $call->headers;
        $bytes = 'POST ' . SiteMcpHttp::PATH . " HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            $bytes .= "{$name}: {$value}\r\n";
        }
        $bytes .= "\r\n" . $call->body;
        self::assertSame(strlen($bytes), socket_write($pair[1], $bytes));

        [$connection, $request] = $this->network->within('a', function () use ($pair): array {
            $connection = new HttpClient($pair[0], server: $this->http);
            $connection->setRouter(self::router());
            $connection->read();

            return [$connection, Hilos::$sr->getNextQueuedSignal()];
        });
        self::assertInstanceOf(HttpRequestDTO::class, $request?->data);
        self::assertSame('a', $request->data->originNodeId);
        $this->forward('a', $request);
        $this->network->run();

        return new McpPeerTestClient($connection, $pair[1], $request->data->correlationId);
    }

    /** @return HttpRouter The server's address with its protocol headers and its MCP mark */
    private static function router(): HttpRouter
    {
        $agentType = HilosAgentType::HILOS_SITE_MCP;
        $router = new HttpRouter();
        $router->addAgentRoute(
            HttpConstants::METHOD_POST,
            SiteMcpHttp::PATH,
            $agentType,
            AgentHttpRouteRegistry::postHeaders(McpDeliveryFixtureHilos::AGENTS, $agentType, SiteMcpHttp::PATH),
        );
        $router->markMcpRoute(HttpConstants::METHOD_POST, SiteMcpHttp::PATH);

        return $router;
    }

    private function site(): McpDeliverySiteAgent
    {
        $site = $this->workers[HilosAgentType::HILOS_SITE_MCP]->agent(HilosAgentType::HILOS_SITE_MCP);
        self::assertInstanceOf(McpDeliverySiteAgent::class, $site);

        return $site;
    }

    /** @return list<int> Calls that entered the executor of the quote and the one of the note */
    private function entries(): array
    {
        $entries = [];
        foreach ([McpDeliveryFixtureQuoteAgent::AGENT_TYPE, McpDeliveryFixtureNoteAgent::AGENT_TYPE] as $agentType) {
            $executor = $this->workers[$agentType]->agent($agentType);
            self::assertInstanceOf(McpDeliveryFixtureExecutor::class, $executor);
            $entries[] = $executor->entries;
        }

        return $entries;
    }

    /**
     * @param string $node Sending node
     * @return list<string> Agent signals by name and HTTP messages by type that reached the other node over the present link
     */
    private function signalsFrom(string $node): array
    {
        $signals = [];
        foreach ($this->pipe->deliveredFrames($node) as $line) {
            $type = ScriptedPeerTransport::frameType($line);
            if ($type !== PeerSignalDTO::MESSAGE_TYPE && $type !== PeerHttpReplyDTO::MESSAGE_TYPE) {
                continue;
            }
            $signal = PeerDTO::fromWire($line)->signal;
            $signals[] = $signal->signalType->getType() === SignalTypeConstants::AGENT_SIGNAL
                ? $signal->signalName->getName()
                : $signal->signalType->getType();
        }

        return $signals;
    }

    /**
     * Checks every fact so far and that each of them was reported on the server's node.
     *
     * @param list<array<string, mixed>> $facts Fields of the facts analytics must have by now
     */
    private function assertReported(array $facts): void
    {
        self::assertSame($facts, $this->facts);
        $cluster = $this->network->within(self::NODES[HilosAgentType::HILOS_SITE_MCP], static fn (): ?ClusterContext => Hilos::$cluster);
        foreach ($this->reporters as $reporter) {
            self::assertSame($cluster, $reporter);
        }
    }

    /**
     * Reads the usual accounting of the requests that entered node a.
     *
     * @return list<?int> Status of each record, null for a client that left, oldest first
     */
    private function accountedStatuses(): array
    {
        return $this->network->within('a', static function (): array {
            Hilos::$ac->flush();
            $statuses = [];
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                self::assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $signal->signalName->getName());
                foreach ($signal->data->data->lines as $line) {
                    $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    self::assertSame(
                        [AnalyticsJournalRecord::TYPE_API_REQUEST, HttpConstants::METHOD_POST, SiteMcpHttp::PATH],
                        [
                            $record[AnalyticsJournalRecord::KEY_TYPE],
                            $record[AnalyticsJournalRecord::KEY_METHOD],
                            $record[AnalyticsJournalRecord::KEY_PATH],
                        ],
                    );
                    $statuses[] = $record[AnalyticsJournalRecord::KEY_STATUS];
                }
            }

            return $statuses;
        });
    }

    /**
     * @param AnalyticsMcpOutcome $outcome How the call ended
     * @return array<string, mixed> Fields of the fact about {@see askQuote()}
     */
    private static function quoteFact(AnalyticsMcpOutcome $outcome): array
    {
        return (array)new AnalyticsMcpCall(
            McpDeliveryFixtureHilos::QUOTE,
            McpLevel::READ,
            $outcome,
            0,
            self::QUOTE_CLIENT,
            McpAddress::SITE,
            null,
            self::PERSON_ID,
        );
    }

    /** @return array<string, mixed> Fields of the fact about a finished {@see askNoteChange()} */
    private static function noteFact(): array
    {
        return (array)new AnalyticsMcpCall(
            McpDeliveryFixtureHilos::NOTE_CHANGE,
            McpLevel::CHANGE,
            AnalyticsMcpOutcome::OK,
            0,
            self::NOTE_CLIENT,
            McpAddress::SITE,
            null,
            self::PERSON_ID,
        );
    }

    /** What the executor of the note tells about {@see askNoteChange()}. */
    private static function noteResult(): string
    {
        return self::executed(McpDeliveryFixtureNoteAgent::AGENT_TYPE, 'fixture_note_change', '{"id":3,"text":"New"}');
    }

    /**
     * @param string $executor Agent that executed the call
     * @param string $operation Operation it executed
     * @param string $arguments Arguments it was given, as JSON
     */
    private static function executed(string $executor, string $operation, string $arguments): string
    {
        return '{"status":"ok","outcome":null,"errors":[],"value":{"executor":"' . $executor . '","pid":' . getmypid()
            . ',"operation":"' . $operation . '","userId":' . self::PERSON_ID . ',"arguments":' . $arguments . '}}';
    }

    /**
     * @param string $id JSON-RPC id of the client, as JSON
     * @param string $result Result it gets
     * @return string Every byte of the HTTP response
     */
    private static function response(string $id, string $result): string
    {
        $body = '{"jsonrpc":"2.0","id":' . $id . ',"result":' . $result . '}';

        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: keep-alive\r\nContent-Length: "
            . strlen($body) . "\r\n\r\n" . $body;
    }
}

/** A client whose request node a parked. */
final readonly class McpPeerTestClient
{
    /** Most bytes read off the client's end in one call */
    private const int READ_BYTES = 65536;

    /**
     * @param HttpClient $connection Its connection on node a
     * @param Socket $end The end it holds itself
     * @param string $correlationId Id its request is parked under
     */
    public function __construct(public HttpClient $connection, private Socket $end, public string $correlationId)
    {
    }

    /** @return string Bytes the client received since the last look */
    public function received(): string
    {
        $this->connection->write();

        return new PlainSocketTransport($this->end)->read(self::READ_BYTES);
    }
}
