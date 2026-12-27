<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\API\Router\HttpRouter;
use Hilos\API\Router\ParkedHttpRequest;
use Hilos\Auth\Session\SessionCookieName;
use Hilos\Auth\Session\SessionToken;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Topology\AgentHttpRouteRegistry;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpServerInfo;
use Hilos\Mcp\Site\SiteMcpHttp;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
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

    private SiteMcpFixtureAgent $agent;

    /** @var class-string<Hilos> */
    private string $previousApp;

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
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SiteMcpFixtureHilos::class);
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
        $this->agent = new SiteMcpFixtureAgent();
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        Hilos::$env = $this->previousEnv;
        Hilos::$sr = $this->previousSignalRouter;
        Hilos::$ac = $this->previousCollector;
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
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

    public function testTheLegacyExchangeRunsOverOneConnection(): void
    {
        $host = [HttpConstants::HEADER_HOST => 'example.org'];
        $initialize = SiteMcpFixtureRequest::initialize();
        $initialized = SiteMcpFixtureRequest::initialized();
        $ping = SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING, id: 2);

        $this->send($host + $initialize->headers, $initialize->body);
        $this->letTheAgentAnswer();
        self::assertSame(
            self::jsonResponse(
                '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-11-25","capabilities":{"tools":{}},'
                . '"serverInfo":{"name":"hilos","version":"' . McpServerInfo::describe()['version'] . '"}}}',
            ),
            $this->receive(),
        );

        $this->send($host + $initialized->headers, $initialized->body);
        $this->letTheAgentAnswer();
        self::assertSame(
            "HTTP/1.1 202 Accepted\r\nCache-Control: no-store\r\nConnection: keep-alive\r\nContent-Length: 0\r\n\r\n",
            $this->receive(),
        );

        $this->send($host + $ping->headers, $ping->body);
        $this->letTheAgentAnswer();
        self::assertSame(self::jsonResponse('{"jsonrpc":"2.0","id":2,"result":{}}'), $this->receive());
    }

    /** @return iterable<string, array{bool, int|string}> Revision and request ID on the wire */
    public static function toolRevisions(): iterable
    {
        yield 'self-contained' => [true, 0];
        yield 'negotiated' => [false, '0'];
    }

    #[DataProvider('toolRevisions')]
    public function testTheToolListAndEmptySearchTravelOverHttp(bool $modern, int|string $id): void
    {
        $list = $modern
            ? SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_LIST, id: $id)
            : SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_LIST, id: $id);
        $result = $this->exchangeToolMessage($list, $id);
        self::assertSame(['find_operation', 'run_read', 'run_change', 'run_delete'], array_column($result['tools'], 'name'));
        unset($result['tools']);
        self::assertSame($modern ? ['resultType' => 'complete', 'ttlMs' => 0, 'cacheScope' => 'private'] : [], $result);

        $search = self::toolRequest($modern, $id, 'find_operation', ['query' => '']);
        self::assertSame(
            [
                'content' => [['type' => 'text', 'text' => '{"operations":[]}']],
                'structuredContent' => ['operations' => []],
                'isError' => false,
            ] + ($modern ? ['resultType' => 'complete'] : []),
            $this->exchangeToolMessage($search, $id),
        );
    }

    #[DataProvider('toolRevisions')]
    public function testBrowserCookiesDoNotSignInAnMcpCaller(bool $modern, int|string $id): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, McpDeliveryFixtureHilos::class);
        $facts = [];
        Hilos::$ac = new AnalyticsCollector(static function (AnalyticsMcpCall $call) use (&$facts): void {
            $facts[] = $call;
        });
        $call = self::toolRequest($modern, $id, 'run_change', [
            'operation' => McpDeliveryFixtureHilos::NOTE_CHANGE,
            'params' => ['id' => 3, 'text' => 'Revised note'],
        ]);
        $content = ['outcome' => 'sign_in_required', 'errors' => ['Sign in to call this operation.']];
        $expected = [
            'content' => [['type' => 'text', 'text' => json_encode($content, JSON_THROW_ON_ERROR)]],
            'structuredContent' => $content,
            'isError' => true,
        ] + ($modern ? ['resultType' => 'complete'] : []);
        $token = SessionToken::mint();
        $cookie = $call->withHeader(HttpConstants::HEADER_COOKIE, SessionCookieName::resolve() . '=' . $token);
        self::assertSame($expected, $this->exchangeToolMessage($cookie, $id, $token));
        self::assertCount(1, $facts);
        self::assertSame($expected, $this->exchangeToolMessage($call, $id));
        self::assertCount(2, $facts);
        foreach ($facts as $fact) {
            self::assertNull($fact->userId);
            self::assertSame(McpDeliveryFixtureHilos::NOTE_CHANGE, $fact->operation);
            self::assertSame(McpLevel::CHANGE, $fact->level);
            self::assertSame(AnalyticsMcpOutcome::SIGN_IN_REQUIRED, $fact->outcome);
        }
    }

    public function testAGetForAnEventStreamIsRefusedAndTheAgentIsNotAsked(): void
    {
        $this->send(
            [HttpConstants::HEADER_HOST => 'example.org', 'Accept' => 'text/event-stream'],
            '',
            HttpConstants::METHOD_GET,
        );

        self::assertSame(
            "HTTP/1.1 405 Method Not Allowed\r\nAllow: POST\r\nCache-Control: no-store\r\n"
            . "Connection: keep-alive\r\nContent-Length: 0\r\n\r\n",
            $this->receive(),
        );
        self::assertNull(Hilos::$sr?->getNextQueuedSignal(), 'no request left for the agent');

        $call = SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER);
        $this->send([HttpConstants::HEADER_HOST => 'example.org'] + $call->headers, $call->body);
        $this->letTheAgentAnswer();
        self::assertSame(self::discoveryResponse(), $this->receive(), 'the next POST is served on the same connection');
    }

    /** @param array<string, mixed> $arguments Arguments sent over HTTP */
    private static function toolRequest(bool $modern, int|string $id, string $name, array $arguments): SiteMcpFixtureRequest
    {
        $params = ['name' => $name, 'arguments' => $arguments];

        return $modern
            ? SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, $params, $id, McpProtocolVersion::REVISION_2026_07_28)
            : SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_CALL, $params, $id);
    }

    /**
     * @param ?string $presentedToken When supplied, the token the router must recognize before parking
     * @return array<string, mixed> Result carried by one complete HTTP response
     */
    private function exchangeToolMessage(SiteMcpFixtureRequest $message, int|string $id, ?string $presentedToken = null): array
    {
        $this->send([HttpConstants::HEADER_HOST => 'example.org'] + $message->headers, $message->body);
        self::assertSame('', $this->receive());
        if ($presentedToken !== null) {
            $parked = new ReflectionProperty(HttpClient::class, 'parked')->getValue($this->client);
            self::assertInstanceOf(ParkedHttpRequest::class, $parked);
            self::assertSame($presentedToken, $parked->analytics?->sessionToken);
        }
        $this->letTheAgentAnswer();
        $bytes = $this->receive();
        [, $body] = explode("\r\n\r\n", $bytes, 2);
        self::assertSame(self::jsonResponse($body), $bytes);
        self::assertSame('', $this->receive());
        $answer = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['jsonrpc', 'id', 'result'], array_keys($answer));
        self::assertSame('2.0', $answer['jsonrpc']);
        self::assertSame($id, $answer['id']);

        return $answer['result'];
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
        return self::jsonResponse(
            '{"jsonrpc":"2.0","id":1,"result":{"resultType":"complete","supportedVersions":["2026-07-28","2025-11-25"],"capabilities":{"tools":{}},'
            . '"ttlMs":3600000,"cacheScope":"public","_meta":{"io.modelcontextprotocol/serverInfo":{"name":"hilos","version":"'
            . McpServerInfo::describe()['version'] . '"}}}}',
        );
    }

    /**
     * @param string $body JSON-RPC message
     * @return string Whole response that carries it
     */
    private static function jsonResponse(string $body): string
    {
        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nCache-Control: no-store\r\n"
            . "Connection: keep-alive\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
    }

    /**
     * Sends one request to the MCP address and lets the master read it.
     *
     * @param array<string, string> $headers Header values by the name the client writes
     * @param string $body Request body
     * @param string $method HTTP method
     */
    private function send(array $headers, string $body, string $method = HttpConstants::METHOD_POST): void
    {
        $bytes = $method . ' ' . SiteMcpHttp::PATH . " HTTP/1.1\r\n";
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
        self::assertNull($asked->data->sessionToken);
        self::assertArrayNotHasKey(strtolower(HttpConstants::HEADER_COOKIE), $asked->data->headers);
        $this->agent->onSignalHttpRequest($asked->data, SignalSource::DAEMON, $asked->signalName->getName());

        $answered = Hilos::$sr?->getNextQueuedSignal();
        self::assertSame(SignalTypeConstants::HTTP_REPLY, $answered?->signalType->getType());
        self::assertInstanceOf(HttpReplyDTO::class, $answered->data);
        self::assertSame($asked->data->correlationId, $answered->data->correlationId);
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
