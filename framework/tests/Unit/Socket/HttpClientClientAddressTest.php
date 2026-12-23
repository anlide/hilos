<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\API\Router\HttpRouter;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\SocketException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Socket;

/**
 * The address an HTTP request without a session is recorded under (HIL-2663).
 *
 * The rule is the handshake's own, held whole by WebSocketClientHandshakeClientIpTest. Here it is
 * driven through the HTTP head, and what HTTP adds to it is pinned: every request of a kept
 * connection settles its own address, every way a request can end carries it, and a request nobody
 * records asks for none.
 */
final class HttpClientClientAddressTest extends TestCase
{
    private const string AGENT_PATH = '/_test/file';

    private const string HANDLER_PATH = '/_test/echo';

    private const string UNKNOWN_PATH = '/_test/missing';

    private const string AGENT_TYPE = 'test_files_agent';

    private const string PROXY_NETWORK = '10.0.0.0/8';

    private const string PROXY_IP = '10.1.2.3';

    private const string VISITOR_IP = '203.0.113.7';

    private const string USER_AGENT = 'UnitAgent/1.0';

    private const string ACCEPT_LANGUAGE = 'de-DE,de;q=0.9';

    /** Most bytes read off the peer's end in one call */
    private const int PEER_READ_BYTES = 65536;

    /** @var array<int, Socket> Sockets still owned by the test, by object id */
    private array $sockets = [];

    private ?SignalRouter $previousRouter = null;

    private ?AnalyticsCollector $previousCollector = null;

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        $this->previousEnv = Hilos::$env;
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector();
        Hilos::$env = new EnvAccessor();
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        $this->sockets = [];
        Hilos::$sr = $this->previousRouter;
        Hilos::$ac = $this->previousCollector;
        Hilos::$env = $this->previousEnv;
        putenv(EnvConstants::HILOS_TRUSTED_PROXIES->name);

        parent::tearDown();
    }

    /**
     * @param string $peerIp Address of the TCP peer, blank when it has no name
     * @param ?string $realIp X-Real-IP the request carries, or null to leave the header out
     * @param ?string $expected Address the request is recorded under
     */
    #[DataProvider('addresses')]
    public function testTheRequestIsAnsweredAndRecordedUnderTheAddressTheRuleNames(string $peerIp, ?string $realIp, ?string $expected): void
    {
        $this->trustNetworks(self::PROXY_NETWORK);
        [$client, $peer] = $this->connect($peerIp);

        $this->send($peer, $this->get(self::HANDLER_PATH, $realIp));
        $client->read();

        self::assertSame(HttpConstants::HTTP_OK, $this->statusOf($this->receive($peer)));
        $records = $this->analyticsRecords();
        self::assertCount(1, $records);
        self::assertSame(AnalyticsJournalRecord::TYPE_API_REQUEST, $records[0]['t']);
        self::assertSame($expected, $records[0]['ip']);
    }

    /** @return iterable<string, array{string, ?string, ?string}> Peer, X-Real-IP and the recorded address */
    public static function addresses(): iterable
    {
        yield 'a direct client is its own address' => ['192.168.1.5', self::VISITOR_IP, '192.168.1.5'];
        yield 'a trusted proxy names an IPv4 visitor' => [self::PROXY_IP, self::VISITOR_IP, self::VISITOR_IP];
        yield 'a trusted proxy names an IPv6 visitor' => [self::PROXY_IP, '2001:db8::7', '2001:db8::7'];
        yield 'a trusted proxy without the header' => [self::PROXY_IP, null, self::PROXY_IP];
        yield 'a trusted proxy with a value that is no address' => [self::PROXY_IP, 'not-an-address', self::PROXY_IP];
        yield 'a peer without a name' => ['', self::VISITOR_IP, null];
    }

    public function testEveryRequestOfAKeptConnectionIsRecordedUnderItsOwnAddress(): void
    {
        $this->trustNetworks(self::PROXY_NETWORK);
        [$client, $peer] = $this->connect(self::PROXY_IP);

        foreach ([self::VISITOR_IP, '198.51.100.9'] as $realIp) {
            $this->send($peer, $this->get(self::HANDLER_PATH, $realIp));
            $client->read();
            self::assertSame(HttpConstants::HTTP_OK, $this->statusOf($this->receive($peer)));
        }

        self::assertFalse($client->shouldClose());
        self::assertSame([self::VISITOR_IP, '198.51.100.9'], array_column($this->analyticsRecords(), 'ip'));
        self::assertSame(2, $client->peerReads);
    }

    public function testEveryOutcomeOfARequestCarriesTheSameClientDetails(): void
    {
        $this->trustNetworks(self::PROXY_NETWORK);
        $server = new HttpServer('127.0.0.1', 0);

        foreach ([self::HANDLER_PATH, self::UNKNOWN_PATH] as $path) {
            [$client, $peer] = $this->connect(self::PROXY_IP, $server);
            $this->send($peer, $this->get($path, self::VISITOR_IP));
            $client->read();
        }

        [$answered, $answeredPeer] = $this->connect(self::PROXY_IP, $server);
        $this->send($answeredPeer, $this->get(self::AGENT_PATH, self::VISITOR_IP));
        $answered->read();
        [$left, $leftPeer] = $this->connect(self::PROXY_IP, $server);
        $this->send($leftPeer, $this->get(self::AGENT_PATH, self::VISITOR_IP));
        $left->read();

        $records = $this->analyticsRecords($parked);
        self::assertCount(2, $parked);
        $server->deliver($parked[0]->correlationId, HttpReplyDTO::refusal($parked[0], HttpConstants::HTTP_GONE));
        $left->close();
        $records = [...$records, ...$this->analyticsRecords()];

        self::assertSame(
            [HttpConstants::HTTP_OK, HttpConstants::HTTP_NOT_FOUND, HttpConstants::HTTP_GONE, null],
            array_column($records, 'status'),
        );
        foreach ($records as $record) {
            self::assertNull($record['sessionToken']);
            self::assertSame(self::VISITOR_IP, $record['ip']);
            self::assertSame(self::USER_AGENT, $record['userAgent']);
            self::assertSame(self::ACCEPT_LANGUAGE, $record['acceptLanguage']);
        }
    }

    public function testWithoutACollectorTheRequestIsServedAndNoAddressIsAskedFor(): void
    {
        $this->trustNetworks('not-a-network');
        [$client, $peer] = $this->connect(self::PROXY_IP);
        Hilos::$ac = null;

        $this->send($peer, $this->get(self::HANDLER_PATH, self::VISITOR_IP));
        $client->read();

        self::assertSame(HttpConstants::HTTP_OK, $this->statusOf($this->receive($peer)));
        self::assertSame(0, $client->peerReads);
    }

    /** A client may reset right after its request: the bytes are still readable, its address is already gone. */
    public function testARequestWhoseClientHasResetIsStillHandledAndRecordedWithoutAnAddress(): void
    {
        [$near, $far] = $this->tcpPair();
        $this->send($far, $this->get(self::HANDLER_PATH, null));
        self::assertTrue(socket_set_option($far, SOL_SOCKET, SO_LINGER, ['l_onoff' => 1, 'l_linger' => 0]));
        $this->close($far);
        self::assertFalse(@socket_getpeername($near, $ip), 'the reset has reached the server end');
        $client = new HttpClient($near);
        $client->setRouter($this->router());

        try {
            $client->read();
            self::fail('The answer to a reset connection has nowhere to go');
        } catch (SocketException) {
            $records = $this->analyticsRecords();
        }

        self::assertSame([HttpConstants::HTTP_OK], array_column($records, 'status'));
        self::assertNull($records[0]['ip']);
        self::assertSame(self::USER_AGENT, $records[0]['userAgent']);
    }

    /** @param string $networks Comma-separated networks to configure as trusted */
    private function trustNetworks(string $networks): void
    {
        putenv(EnvConstants::HILOS_TRUSTED_PROXIES->name . '=' . $networks);
    }

    /**
     * @param string $peerIp Address the client reports for its TCP peer
     * @param ?HttpServer $server Server holding parked requests, or null when the case parks none
     * @return array{HttpClientClientAddressTestClient, Socket} Client, and the peer's end of the pair
     */
    private function connect(string $peerIp, ?HttpServer $server = null): array
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        self::assertTrue(socket_set_nonblock($pair[0]));
        $this->sockets[spl_object_id($pair[1])] = $pair[1];

        $client = new HttpClientClientAddressTestClient($pair[0], server: $server);
        $client->peerIp = $peerIp;
        $client->setRouter($this->router());

        return [$client, $pair[1]];
    }

    /** @return array{Socket, Socket} Accepted nonblocking end and the client's end of one loopback connection */
    private function tcpPair(): array
    {
        $listener = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertInstanceOf(Socket::class, $listener);
        $this->sockets[spl_object_id($listener)] = $listener;
        self::assertTrue(socket_bind($listener, '127.0.0.1', 0));
        self::assertTrue(socket_listen($listener, 1));
        self::assertTrue(socket_getsockname($listener, $host, $port));

        $far = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        self::assertInstanceOf(Socket::class, $far);
        $this->sockets[spl_object_id($far)] = $far;
        self::assertTrue(socket_connect($far, $host, $port));
        $near = socket_accept($listener);
        self::assertInstanceOf(Socket::class, $near);
        self::assertTrue(socket_set_nonblock($near));

        return [$near, $far];
    }

    /** @param Socket $socket Test-owned end to close now */
    private function close(Socket $socket): void
    {
        socket_close($socket);
        unset($this->sockets[spl_object_id($socket)]);
    }

    /** @return HttpRouter One address an agent answers, one a handler does */
    private function router(): HttpRouter
    {
        $router = new HttpRouter();
        $router->addAgentRoute(HttpConstants::METHOD_GET, self::AGENT_PATH, self::AGENT_TYPE);
        $router->addRoute(HttpConstants::METHOD_GET, self::HANDLER_PATH, static fn (): array => ['echo' => 'ok']);

        return $router;
    }

    /**
     * @param string $path Request path
     * @param ?string $realIp X-Real-IP value, or null to leave the header out
     * @return string Raw request of a client that presents no session token
     */
    private function get(string $path, ?string $realIp): string
    {
        return "GET {$path} HTTP/1.1\r\nHost: daemon\r\nUser-Agent: " . self::USER_AGENT
            . "\r\nAccept-Language: " . self::ACCEPT_LANGUAGE . "\r\n"
            . ($realIp === null ? '' : "X-Real-IP: {$realIp}\r\n") . "\r\n";
    }

    /**
     * @param Socket $peer Peer's end of the connection
     * @param string $bytes Bytes to write
     */
    private function send(Socket $peer, string $bytes): void
    {
        self::assertSame(strlen($bytes), socket_write($peer, $bytes));
    }

    /**
     * @param Socket $peer Peer's end of the connection
     * @return string Bytes the client has written so far
     */
    private function receive(Socket $peer): string
    {
        $read = [$peer];
        $write = null;
        $except = null;
        self::assertSame(1, socket_select($read, $write, $except, 0), 'the client has answered');

        return (string)socket_read($peer, self::PEER_READ_BYTES);
    }

    /**
     * @param string $response One raw response
     * @return int Its status code
     */
    private function statusOf(string $response): int
    {
        self::assertSame(1, preg_match('#^HTTP/1\.1 (\d{3}) #', $response, $matches));

        return (int)$matches[1];
    }

    /**
     * Takes everything queued so far: the journal's records, and the requests handed to the agent.
     *
     * @param ?list<HttpRequestDTO> $parked Requests the agent was handed, in the order they arrived
     * @return list<array<string, mixed>> Journal records of the requests that have ended
     */
    private function analyticsRecords(?array &$parked = null): array
    {
        Hilos::$ac?->flush();
        $parked = [];
        $records = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->data instanceof HttpRequestDTO) {
                $parked[] = $signal->data;
                continue;
            }
            self::assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $signal->signalName->getName());
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            $batch = $signal->data->data;
            self::assertInstanceOf(AnalyticsJournalAppendSignalData::class, $batch);
            foreach ($batch->lines as $line) {
                $records[] = (array)json_decode($line, true);
            }
        }

        return $records;
    }
}

/** HTTP client whose TCP peer is named by the test, and which counts how often it was asked for. */
final class HttpClientClientAddressTestClient extends HttpClient
{
    /** @var string Peer address the client reports; blank stands for "no peer name" */
    public string $peerIp = '';

    public int $peerReads = 0;

    /** @return string Peer address set by the test */
    protected function getClientIp(): string
    {
        $this->peerReads++;

        return $this->peerIp;
    }
}
