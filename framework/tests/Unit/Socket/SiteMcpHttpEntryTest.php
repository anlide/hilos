<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\API\Router\HttpRouter;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpServerInfo;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Socket;

/**
 * The Site MCP address from the bytes a client sends to the bytes it receives.
 *
 * The route, its headers and its MCP mark come from the topology of a project that turned the
 * server on; the request crosses the HTTP client, the router and the agent, and so does the reply.
 */
final class SiteMcpHttpEntryTest extends TestCase
{
    /** Most bytes read off the peer's end in one call */
    private const int PEER_READ_BYTES = 65536;

    private HttpServer $server;

    private HttpClient $client;

    /** The end of the connection the MCP client holds */
    private Socket $peer;

    /** @var list<Socket> Sockets closed after each test */
    private array $sockets = [];

    private ?EnvAccessor $previousEnv = null;

    private ?SignalRouter $previousSignalRouter = null;

    private ?AnalyticsCollector $previousCollector = null;

    private string|false $previousOrigins = false;

    /** Connects a client to an installation whose only address is https://example.org. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousSignalRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = null;
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://example.org');

        socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $this->sockets);
        self::assertTrue(socket_set_nonblock($this->sockets[0]));
        $this->peer = $this->sockets[1];
        $this->server = new HttpServer('127.0.0.1', 0);
        $this->client = new HttpClient($this->sockets[0], server: $this->server);
        $this->client->setRouter(self::router());
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$ac = $this->previousCollector;
        $this->previousOrigins === false
            ? putenv(EnvConstants::HILOS_ORIGINS->name)
            : putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);
        parent::tearDown();
    }

    public function testDiscoveryIsAnsweredOverTheConnectionItCameIn(): void
    {
        $call = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER);

        $this->send([HttpConstants::HEADER_HOST => 'example.org'] + $call->headers, $call->body);
        self::assertSame('', $this->receive(), 'nothing is answered before the agent replies');
        $this->letTheAgentAnswer();

        self::assertSame(self::discoveryResponse(), $this->receive());
    }

    /** @return iterable<string, array{int}> Case a client writes its header names in */
    public static function headerNameCases(): iterable
    {
        yield 'lower case' => [CASE_LOWER];
        yield 'upper case' => [CASE_UPPER];
    }

    #[DataProvider('headerNameCases')]
    public function testHeaderNamesAreReadInAnyCase(int $case): void
    {
        $call = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER);

        $this->send(array_change_key_case([HttpConstants::HEADER_HOST => 'example.org'] + $call->headers, $case), $call->body);
        $this->letTheAgentAnswer();

        self::assertSame(self::discoveryResponse(), $this->receive());
    }

    public function testAClientStillSetUpForTheFormerDomainIsRefusedAndTheAgentIsNotAsked(): void
    {
        $call = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER);

        $this->send([HttpConstants::HEADER_HOST => 'old.example.org'] + $call->headers, $call->body);

        self::assertSame(
            "HTTP/1.1 421 Misdirected Request\r\nContent-Type: application/json\r\nCache-Control: no-store\r\n"
            . "Connection: keep-alive\r\nContent-Length: 31\r\n\r\n"
            . '{"error":"Misdirected Request"}',
            $this->receive(),
        );
        self::assertNull(Hilos::$sr?->getNextQueuedSignal(), 'no request left for the agent');

        $this->send([HttpConstants::HEADER_HOST => 'example.org'] + $call->headers, $call->body);
        $this->letTheAgentAnswer();
        self::assertSame(self::discoveryResponse(), $this->receive(), 'the corrected client is served on the same connection');
    }

    /** @return HttpRouter Agent addresses and MCP marks of the fixture project, mounted in the daemon's order */
    private static function router(): HttpRouter
    {
        $router = new HttpRouter();
        foreach (SiteMcpFixtureHilos::getHttpAgentRoutes() as $method => $paths) {
            foreach ($paths as $path => $agentType) {
                $router->addAgentRoute(
                    $method,
                    $path,
                    $agentType,
                    AgentHttpRouteRegistry::postHeaders(SiteMcpFixtureHilos::AGENTS, $agentType, $path),
                );
            }
        }
        foreach (SiteMcpFixtureHilos::getMcpHttpAgentRoutes() as $method => $paths) {
            foreach (array_keys($paths) as $path) {
                $router->markMcpRoute($method, $path);
            }
        }

        return $router;
    }

    /** @return string Whole response to server/discover */
    private static function discoveryResponse(): string
    {
        $body = '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{},'
            . '"ttlMs":3600000,"cacheScope":"public","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"hilos","version":"'
            . McpServerInfo::describe()['version'] . '"}}}}';

        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nCache-Control: no-store\r\n"
            . "Connection: keep-alive\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
    }

    /**
     * Sends one POST to the MCP address and lets the master read it.
     *
     * @param array<string, string> $headers Header values by the name the client writes
     * @param string $body Request body
     */
    private function send(array $headers, string $body): void
    {
        $bytes = 'POST ' . SiteMcpHttp::PATH . " HTTP/1.1\r\n";
        foreach ($headers + [HttpConstants::HEADER_CONTENT_LENGTH => (string)strlen($body)] as $name => $value) {
            $bytes .= "{$name}: {$value}\r\n";
        }
        $bytes .= "\r\n" . $body;

        self::assertSame(strlen($bytes), socket_write($this->peer, $bytes));
        $this->client->read();
        $this->client->write();
    }

    /** Hands the one queued request to the agent, as its worker does, and its reply to the connection. */
    private function letTheAgentAnswer(): void
    {
        $asked = Hilos::$sr?->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::HTTP_REQUEST, $asked?->signalType->getType());
        self::assertInstanceOf(HttpRequestDTO::class, $asked->data);
        (new SiteMcpFixtureAgent())->onSignalHttpRequest($asked->data, SignalSource::DAEMON, $asked->signalName->getName());

        $answered = Hilos::$sr?->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::HTTP_REPLY, $answered?->signalType->getType());
        self::assertInstanceOf(HttpReplyDTO::class, $answered->data);
        self::assertNull(Hilos::$sr?->getNextQueuedSignal(), 'one request, one reply');
        $this->server->deliver($answered->signalName->getName(), $answered->data);
        $this->client->write();
    }

    /** @return string Bytes written to the peer so far, empty when there are none */
    private function receive(): string
    {
        $read = [$this->peer];
        $write = null;
        $except = null;
        if (socket_select($read, $write, $except, 0) !== 1) {
            return '';
        }

        return (string)socket_read($this->peer, self::PEER_READ_BYTES);
    }
}
