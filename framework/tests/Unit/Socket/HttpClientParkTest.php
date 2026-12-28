<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\API\Router\HttpRouter;
use Hilos\API\Router\ParkedHttpRequest;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\HilosHttpHeaders;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Daemon\AbandonedCommandSink;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Server\HttpServer;
use Hilos\Socket\SocketException;
use Hilos\Socket\Transport\SocketTransportInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use LogicException;
use Socket;
use stdClass;

/**
 * The master's half of an agent-answered HTTP address: parking the connection, and writing the reply.
 *
 * The HTTP server lives in the master, where the database and the files may not be touched, so a
 * request to an address an agent declares is not answered where it arrives: the connection is held
 * under a correlation id, the request leaves as an HTTP_REQUEST signal, and the agent's reply is
 * written when it comes back. Requests go through the client's own read() and write(), using a
 * socket pair or a local transport with controlled read portions and write acknowledgments.
 */
final class HttpClientParkTest extends TestCase
{
    /** Address the fixture agent answers */
    private const string AGENT_PATH = '/_test/file';

    /** Address an ordinary handler answers */
    private const string HANDLER_PATH = '/_test/echo';

    /** Agent type the fixture address is declared by */
    private const string AGENT_TYPE = 'test_files_agent';

    private const int POST_BODY_LIMIT = 1_048_576;

    /** Most bytes read off the peer's end in one call */
    private const int PEER_READ_BYTES = 65536;

    /** Inclusive byte ceiling for input waiting behind the first request. */
    private const int RETAINED_INPUT_LIMIT = 1_081_344;

    /** Whole refusal of a request sent to an address outside the installation */
    private const string MISDIRECTED = "HTTP/1.1 421 Misdirected Request\r\nContent-Type: application/json\r\n"
        . "Cache-Control: no-store\r\nConnection: keep-alive\r\nContent-Length: 31\r\n\r\n"
        . '{"error":"Misdirected Request"}';

    /** @var list<Socket> Sockets closed after each test */
    private array $sockets = [];

    /** @var ?SignalRouter Router in place before the test, restored after it */
    private ?SignalRouter $previousRouter = null;

    private ?AnalyticsCollector $previousCollector = null;

    private string|false $previousOrigins = false;

    /**
     * Restores the env facade and puts a fresh signal router in place to catch what the client queues.
     *
     * @throws EnvException When the test env cannot be loaded
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (Hilos::$env === null) {
            Hilos::initEnv(dirname(__DIR__, 2));
        }
        $this->previousRouter = Hilos::$sr;
        $this->previousCollector = Hilos::$ac;
        Hilos::$sr = new SignalRouter();
        Hilos::$ac = new AnalyticsCollector();
        $this->previousOrigins = getenv(EnvConstants::HILOS_ORIGINS->name);
        putenv(EnvConstants::HILOS_ORIGINS->name . '=https://example.org');
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            socket_close($socket);
        }
        $this->sockets = [];
        Hilos::$sr = $this->previousRouter;
        Hilos::$ac = $this->previousCollector;
        $this->previousOrigins === false
            ? putenv(EnvConstants::HILOS_ORIGINS->name)
            : putenv(EnvConstants::HILOS_ORIGINS->name . '=' . $this->previousOrigins);

        parent::tearDown();
    }

    /**
     * @throws EnvException When the client or the router cannot read their env values
     * @throws SocketException When a socket of the pair refuses a read or a write
     * @throws HilosException When the client refuses to turn the request into a response
     */
    public function testARequestToAnAgentAddressIsParkedAndHandedToTheAgent(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        [$client, $peer] = $this->connect($server);

        $this->send($peer, $this->get(self::AGENT_PATH . '?id=42', "Hilos-Session-Token: " . str_repeat('a', 32) . "\r\n"));
        $client->read();
        $client->write();

        $this->assertSame('', $this->receive($peer), 'nothing is answered before the agent replies');
        $request = $this->takeRequest();
        $this->assertSame(32, strlen($request->correlationId));
        $this->assertTrue(ctype_xdigit($request->correlationId));
        $this->assertSame(HttpConstants::METHOD_GET, $request->method);
        $this->assertSame(self::AGENT_PATH, $request->path);
        $this->assertSame(['id' => '42'], $request->query);
        $this->assertSame(str_repeat('a', 32), $request->sessionToken);
        $this->assertNull($request->originNodeId, 'off a cluster the reply is written where it parked');
        $this->assertSame([], Hilos::$ac?->captureSignalMeta(), 'parking does not leave an active HTTP cause');
    }

    /**
     * @throws EnvException When the client or the router cannot read their env values
     * @throws SocketException When a socket of the pair refuses a read or a write
     * @throws HilosException When the client refuses to turn the request into a response
     */
    public function testTheAgentReplyIsWrittenWithItsStatusHeadersAndBody(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        $router = $this->router();
        [$client, $peer] = $this->connect($server, $router);
        $this->send($peer, $this->get(self::AGENT_PATH . '?id=42'));
        $client->read();
        $request = $this->takeRequest();

        $server->deliver($request->correlationId, HttpReplyDTO::response($request, HttpConstants::HTTP_OK, [
            HttpConstants::HEADER_CONTENT_TYPE => 'image/png',
        ], "\x89PNG\r\n"));
        $client->write();

        $received = $this->receive($peer);
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $received);
        $this->assertStringContainsString("Content-Type: image/png\r\n", $received);
        $this->assertStringContainsString("Connection: keep-alive\r\n", $received);
        $this->assertStringContainsString("Content-Length: 6\r\n", $received);
        $this->assertStringEndsWith("\r\n\r\n\x89PNG\r\n", $received);
        $this->assertFalse($client->shouldClose());
        $records = $this->analyticsRecords();
        $this->assertCount(1, $records);
        $this->assertSame(AnalyticsJournalRecord::TYPE_API_REQUEST, $records[0]['t']);
        $this->assertSame(HttpConstants::HTTP_OK, $records[0]['status']);
        $tally = $router->traffic()->tally(HttpConstants::METHOD_GET, self::AGENT_PATH, time());
        $this->assertSame(1, $tally->requests);
        $this->assertSame(0, $tally->serverErrors);
    }

    /**
     * @throws EnvException When the client or router cannot read their env values
     * @throws SocketException When the socket refuses a read or write
     * @throws HilosException When the parked request cannot be answered
     */
    public function testAgentRefusalIsCountedAsServerError(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        $router = $this->router();
        [$client, $peer] = $this->connect($server, $router);
        $this->send($peer, $this->get(self::AGENT_PATH));
        $client->read();
        $request = $this->takeRequest();

        $server->deliver($request->correlationId, HttpReplyDTO::refusal($request, HttpConstants::HTTP_SERVICE_UNAVAILABLE));
        $client->write();

        $this->assertSame([HttpConstants::HTTP_SERVICE_UNAVAILABLE], $this->statuses($this->receive($peer)));
        $tally = $router->traffic()->tally(HttpConstants::METHOD_GET, self::AGENT_PATH, time());
        $this->assertSame(1, $tally->requests);
        $this->assertSame(1, $tally->serverErrors);
    }

    /** @return iterable<string, array{string}> Methods answering at the shared path */
    public static function agentMethods(): iterable
    {
        yield 'GET' => [HttpConstants::METHOD_GET];
        yield 'POST' => [HttpConstants::METHOD_POST];
    }

    /**
     * @throws EnvException When the client or the router cannot read their env values
     * @throws SocketException When a socket of the pair refuses a read or a write
     * @throws HilosException When the client refuses to turn the request into a response
     */
    #[DataProvider('agentMethods')]
    public function testARequestBehindAParkedOneWaitsForTheReplyAndIsAnsweredAfterIt(string $method): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        [$client, $peer] = $this->connect($server);

        $first = $method === HttpConstants::METHOD_POST ? $this->postHead(3) . 'one' : $this->get(self::AGENT_PATH . '?id=1');
        $this->send($peer, $first . $this->get(self::HANDLER_PATH));
        $client->read();
        $client->write();

        $this->assertSame('', $this->receive($peer), 'the pipelined request must not overtake the parked one');
        $request = $this->takeRequest();
        $this->assertNull(Hilos::$sr->getNextQueuedSignal(), 'the second request is not a signal');

        $server->deliver($request->correlationId, HttpReplyDTO::refusal($request, HttpConstants::HTTP_NOT_FOUND));
        $client->write();
        $client->read();

        $this->assertSame([HttpConstants::HTTP_NOT_FOUND, HttpConstants::HTTP_OK], $this->statuses($this->receive($peer)));
    }

    public function testAClientCorrectedFromTheFormerDomainIsParkedOnTheSameConnection(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        [$client, $peer] = $this->connect($server, $this->router(installationAddressRequired: true));

        $this->send($peer, $this->get(self::AGENT_PATH, host: 'old.example.org'));
        $client->read();
        $client->write();

        self::assertSame(self::MISDIRECTED, $this->receive($peer));
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'no request left for the agent');
        self::assertFalse($client->shouldClose());

        $this->send($peer, $this->get(self::AGENT_PATH, host: 'example.org'));
        $client->read();
        $client->write();

        self::assertSame('', $this->receive($peer), 'nothing is answered before the agent replies');
        $request = $this->takeRequest();
        self::assertNotNull($server->heldRequestSource($request->correlationId));
        $server->deliver($request->correlationId, HttpReplyDTO::response($request, HttpConstants::HTTP_OK, [], 'report ready'));
        $client->write();
        self::assertSame(
            "HTTP/1.1 200 OK\r\nConnection: keep-alive\r\nContent-Length: 12\r\n\r\nreport ready",
            $this->receive($peer),
        );
    }

    public function testARequestForTheFormerDomainIsRefusedOnAConnectionThatWasServed(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        [$client, $peer] = $this->connect($server, $this->router(installationAddressRequired: true));

        $this->send($peer, $this->get(self::AGENT_PATH, host: 'example.org'));
        $client->read();
        $request = $this->takeRequest();
        $server->deliver($request->correlationId, HttpReplyDTO::response($request, HttpConstants::HTTP_OK, [], 'report ready'));
        $client->write();
        self::assertSame([HttpConstants::HTTP_OK], $this->statuses($this->receive($peer)));

        $this->send($peer, $this->get(self::AGENT_PATH, host: 'old.example.org'));
        $client->read();
        $client->write();

        self::assertSame(self::MISDIRECTED, $this->receive($peer));
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'no request left for the agent');
        self::assertFalse($client->shouldClose());
    }

    public function testAPostAtTheBodyLimitParksOnlyAfterTheLastByteArrives(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        $body = str_repeat("\x00\xff", intdiv(self::POST_BODY_LIMIT, 2));
        $incoming = $this->postHead(strlen($body)) . substr($body, 0, -1);
        $written = '';
        $client = $this->connectBuffered($server, $incoming, $written);
        $client->read();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame('', $written);

        $incoming = substr($body, -1);
        $client->read();
        $request = $this->takeRequest();
        self::assertSame($body, $request->body);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $request->correlationId);
        self::assertNotNull($server->heldRequestSource($request->correlationId));
        $client->read();
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame('', $written);

        $server->deliver($request->correlationId, HttpReplyDTO::response($request, HttpConstants::HTTP_OK, [], 'report accepted'));
        $client->write();
        self::assertSame([HttpConstants::HTTP_OK], $this->statuses($written));
        self::assertNull($server->heldRequestSource($request->correlationId));
    }

    public function testAPostOneByteAboveTheBodyLimitGets413BeforeParking(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        [$client, $peer] = $this->connect($server);

        $this->send($peer, $this->postHead(self::POST_BODY_LIMIT + 1));
        $client->read();
        $client->write();

        self::assertSame($this->retainedInputRefusal(), $this->receive($peer));
        self::assertTrue($client->shouldClose());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
        self::assertSame([], $this->analyticsRecords());
    }

    public function testParkedRequestKeepsInputAtTheLimitAndRefusesOneExtraByteAfterItsAnswer(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        $incoming = $this->get(self::AGENT_PATH);
        $written = '';
        $client = $this->connectBuffered($server, $incoming, $written);
        $client->read();
        $request = $this->takeRequest();
        $hold = $server->heldRequestSource($request->correlationId);
        self::assertNotNull($hold);

        $client->now = 20_000;
        $client->onTick();
        self::assertFalse($client->shouldClose(), 'The parked request already supplied its head');

        $reports = $this->reportQueue(self::RETAINED_INPUT_LIMIT + 1);
        $incoming = substr($reports, 0, self::RETAINED_INPUT_LIMIT);
        $client->read();
        self::assertSame(self::RETAINED_INPUT_LIMIT, $client->bufferedBytes());

        $incoming = substr($reports, self::RETAINED_INPUT_LIMIT);
        $client->read();
        self::assertSame(0, $client->bufferedBytes());
        self::assertSame($hold, $server->heldRequestSource($request->correlationId));
        self::assertFalse($client->hasPendingWrite());

        $incoming = $this->get(self::AGENT_PATH);
        $client->read();
        self::assertSame(0, $client->bufferedBytes());
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        $body = 'report ready';
        $server->deliver($request->correlationId, HttpReplyDTO::response($request, HttpConstants::HTTP_OK, [], $body));
        $client->write();
        $first = "HTTP/1.1 200 OK\r\nConnection: keep-alive\r\nContent-Length: 12\r\n\r\n" . $body;
        self::assertSame($first, $written);
        self::assertTrue($client->hasPendingWrite());

        $client->now = 40_000;
        $client->onTick();
        self::assertFalse($client->shouldClose(), 'The retained-input refusal is still owed');
        $client->write();
        $client->write();
        self::assertSame($first . $this->retainedInputRefusal(), $written);
        self::assertTrue($client->shouldClose());
        self::assertFalse($client->hasPendingWrite());
    }

    /**
     * @param string $connection Connection policy of the first response
     * @param bool $inFirstRead Whether the report queue arrives with the first request
     */
    #[DataProvider('retainedInputArrivals')]
    public function testAQueuedResponseDrainsItsPartialWriteBeforeAnyRefusal(string $connection, bool $inFirstRead): void
    {
        $reports = $this->reportQueue(self::RETAINED_INPUT_LIMIT + 1);
        $incoming = $this->get(self::HANDLER_PATH, HttpConstants::HEADER_CONNECTION . ": {$connection}\r\n");
        if ($inFirstRead) {
            $incoming .= $reports;
        }
        $written = '';
        $prefixBytes = 18;
        $client = $this->connectBuffered(new HttpServer('127.0.0.1', 0), $incoming, $written, $prefixBytes);
        $client->read();
        if (!$inFirstRead) {
            $incoming = $reports;
            $client->read();
        }

        $first = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: {$connection}\r\nContent-Length: 13\r\n\r\n"
            . '{"echo":"ok"}';
        self::assertSame(substr($first, 0, $prefixBytes), $written);
        self::assertSame(0, $client->bufferedBytes());
        self::assertFalse($client->shouldClose());

        $client->write();
        $persistent = $connection === HttpConstants::CONNECTION_VALUE_KEEP_ALIVE;
        self::assertSame($first, $written);
        self::assertSame($persistent, $client->hasPendingWrite());
        self::assertSame(!$persistent, $client->shouldClose());

        $client->write();
        $client->write();
        self::assertSame($persistent ? $first . $this->retainedInputRefusal() : $first, $written);
        self::assertTrue($client->shouldClose());
        self::assertFalse($client->hasPendingWrite());
    }

    /** @return iterable<string, array{string, bool}> Response policies and arrival portions */
    public static function retainedInputArrivals(): iterable
    {
        yield 'keep-alive, same portion' => [HttpConstants::CONNECTION_VALUE_KEEP_ALIVE, true];
        yield 'keep-alive, later portion' => [HttpConstants::CONNECTION_VALUE_KEEP_ALIVE, false];
        yield 'close, same portion' => [HttpConstants::CONNECTION_VALUE_CLOSE, true];
        yield 'close, later portion' => [HttpConstants::CONNECTION_VALUE_CLOSE, false];
    }

    public function testAClientLeavingAfterItsQueueWasRefusedAbandonsTheParkedRequestOnce(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        $sink = new HttpClientParkTestAbandonedSink();
        $server->setAbandonedCommandSink($sink);
        $incoming = $this->get(self::AGENT_PATH) . $this->reportQueue(self::RETAINED_INPUT_LIMIT + 1);
        $written = '';
        $client = $this->connectBuffered($server, $incoming, $written);
        $client->read();
        $request = $this->takeRequest();
        self::assertSame(0, $client->bufferedBytes());
        self::assertNotNull($server->heldRequestSource($request->correlationId));
        self::assertSame([], $sink->abandoned);
        self::assertFalse($client->shouldClose());

        $incoming = null;
        $client->read();
        self::assertTrue($client->shouldClose());
        $client->close();
        $client->close();
        $server->deliver($request->correlationId, HttpReplyDTO::refusal($request, HttpConstants::HTTP_NOT_FOUND));
        $client->write();

        self::assertSame([$request->correlationId], $sink->abandoned);
        self::assertNull($server->heldRequestSource($request->correlationId));
        self::assertFalse($client->hasPendingWrite());
        self::assertSame('', $written);
    }

    /**
     * @throws EnvException When the client or the router cannot read their env values
     * @throws SocketException When a socket of the pair refuses a read or a write
     * @throws HilosException When the client refuses to turn the request into a response
     */
    public function testAConnectionThatClosesWhileParkedIsAbandonedAndItsLateReplyFindsNobody(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        $sink = new HttpClientParkTestAbandonedSink();
        $server->setAbandonedCommandSink($sink);
        $router = $this->router();
        [$client, $peer] = $this->connect($server, $router);
        $this->send($peer, $this->get(self::AGENT_PATH . '?id=42'));
        $client->read();
        $request = $this->takeRequest();

        $client->close();
        $this->sockets = [$peer];

        $this->assertSame([$request->correlationId], $sink->abandoned);
        $server->deliver($request->correlationId, HttpReplyDTO::refusal($request, HttpConstants::HTTP_NOT_FOUND));
        $this->assertSame('', $this->receive($peer), 'a reply to a connection that left is written nowhere');
        $records = $this->analyticsRecords();
        $this->assertCount(1, $records);
        $this->assertSame(AnalyticsJournalRecord::TYPE_API_REQUEST, $records[0]['t']);
        $this->assertNull($records[0]['status']);
        $tally = $router->traffic()->tally(HttpConstants::METHOD_GET, self::AGENT_PATH, time());
        $this->assertSame(1, $tally->requests);
        $this->assertSame(0, $tally->serverErrors);
    }

    #[TestWith([false], 'reversed replies')]
    #[TestWith([true], 'first client leaves')]
    public function testTwoParkedPostsCompleteOnlyOnTheirOwnConnection(bool $firstLeaves): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        $sink = new HttpClientParkTestAbandonedSink();
        $server->setAbandonedCommandSink($sink);
        $router = $this->router();
        [$first, $firstPeer] = $this->connect($server, $router);
        [$second, $secondPeer] = $this->connect($server, $router);
        $firstBody = 'first report contents';
        $secondBody = 'second report contents';
        $firstLabel = 'first report label';
        $secondLabel = 'second report label';
        $token = str_repeat('a', 32);
        $firstHeaders = "x-label: Earlier\r\nX-Label: {$firstLabel}\r\nX-Empty:\r\nHilos-Session-Token: {$token}\r\n";

        $this->send($firstPeer, $this->postHead(strlen($firstBody), $firstHeaders) . $firstBody);
        $first->read();
        $firstRequest = $this->takeRequest();
        $this->send($secondPeer, $this->postHead(strlen($secondBody), "X-Label: {$secondLabel}\r\n0: Numbered\r\n") . $secondBody);
        $second->read();
        $secondRequest = $this->takeRequest();

        self::assertSame($firstBody, $firstRequest->body);
        self::assertSame($secondBody, $secondRequest->body);
        self::assertNull($firstRequest->sessionToken);
        self::assertSame(['x-label' => $firstLabel, 'x-empty' => ''], $firstRequest->headers);
        self::assertSame(['x-label' => $secondLabel, 0 => 'Numbered'], $secondRequest->headers);
        self::assertNotSame($firstRequest->correlationId, $secondRequest->correlationId);
        $firstHold = $server->heldRequestSource($firstRequest->correlationId);
        self::assertNotNull($firstHold);
        $secondHold = $server->heldRequestSource($secondRequest->correlationId);
        self::assertNotNull($secondHold);
        self::assertSame([], $this->analyticsRecords());

        $headers = [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_TEXT];
        $firstReply = HttpReplyDTO::response($firstRequest, HttpConstants::HTTP_NOT_FOUND, $headers, 'first report missing');
        if ($firstLeaves) {
            $first->close();
            unset($this->sockets[0]);
            self::assertSame([$firstRequest->correlationId], $sink->abandoned);
            self::assertNull($server->heldRequestSource($firstRequest->correlationId));
            $server->deliver($firstRequest->correlationId, $firstReply);
            $second->write();
            self::assertSame('', $this->receive($secondPeer));
            self::assertSame($secondHold, $server->heldRequestSource($secondRequest->correlationId));
        }

        $server->deliver(
            $secondRequest->correlationId,
            HttpReplyDTO::response($secondRequest, HttpConstants::HTTP_OK, $headers, 'second receipt'),
        );
        $second->write();
        self::assertSame(
            "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nConnection: keep-alive\r\nContent-Length: 14\r\n\r\nsecond receipt",
            $this->receive($secondPeer),
        );
        self::assertSame('', $this->receive($firstPeer));
        self::assertNull($server->heldRequestSource($secondRequest->correlationId));
        if (!$firstLeaves) {
            self::assertSame($firstHold, $server->heldRequestSource($firstRequest->correlationId));
            $server->deliver($firstRequest->correlationId, $firstReply);
            $first->write();
            self::assertSame(
                "HTTP/1.1 404 Not Found\r\nContent-Type: text/plain\r\nConnection: keep-alive\r\nContent-Length: 20\r\n\r\nfirst report missing",
                $this->receive($firstPeer),
            );
            self::assertSame([], $sink->abandoned);
        }
        self::assertSame('', $this->receive($secondPeer));
        self::assertNull($server->heldRequestSource($firstRequest->correlationId));
        $records = $this->analyticsRecords([$firstBody, $secondBody, $firstLabel, $secondLabel, 'Numbered']);
        self::assertSame(
            $firstLeaves ? [null, HttpConstants::HTTP_OK] : [HttpConstants::HTTP_OK, HttpConstants::HTTP_NOT_FOUND],
            array_column($records, 'status'),
        );
        self::assertSame(
            $firstLeaves ? [$token, null] : [null, $token],
            array_column($records, AnalyticsJournalRecord::KEY_SESSION_TOKEN),
        );
        self::assertSame([HttpConstants::METHOD_POST, HttpConstants::METHOD_POST], array_column($records, AnalyticsJournalRecord::KEY_METHOD));
        self::assertSame(2, $router->traffic()->tally(HttpConstants::METHOD_POST, self::AGENT_PATH, time())->requests);
    }

    /**
     * @throws EnvException When the client or the router cannot read their env values
     * @throws SocketException When a socket of the pair refuses a read or a write
     * @throws HilosException When the client refuses to turn the request into a response
     */
    public function testAReplyToACorrelationIdNobodyHoldsIsDropped(): void
    {
        $server = new HttpServer('127.0.0.1', 0);
        [$client, $peer] = $this->connect($server);
        $this->send($peer, $this->get(self::AGENT_PATH . '?id=42'));
        $client->read();
        $request = $this->takeRequest();
        $stranger = new HttpRequestDTO(str_repeat('f', 32), HttpConstants::METHOD_GET, self::AGENT_PATH, [], null, null);

        $server->deliver($stranger->correlationId, HttpReplyDTO::refusal($stranger, HttpConstants::HTTP_NOT_FOUND));
        $client->write();

        $this->assertSame('', $this->receive($peer), 'only the reply to its own request reaches a parked connection');
        $server->deliver($request->correlationId, HttpReplyDTO::refusal($request, HttpConstants::HTTP_NOT_FOUND));
        $client->write();
        $this->assertSame([HttpConstants::HTTP_NOT_FOUND], $this->statuses($this->receive($peer)));
    }

    /**
     * @throws EnvException When the client or the router cannot read their env values
     * @throws SocketException When a socket of the pair refuses a read or a write
     * @throws HilosException When the client refuses to turn the request into a response
     */
    public function testAnOrdinaryRouteIsStillAnsweredWhereItArrives(): void
    {
        [$client, $peer] = $this->connect(new HttpServer('127.0.0.1', 0));

        $this->send($peer, $this->get(self::HANDLER_PATH));
        $client->read();

        $this->assertSame([HttpConstants::HTTP_OK], $this->statuses($this->receive($peer)));
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /**
     * @throws EnvException When the client or router cannot read their env values
     * @throws SocketException When the socket refuses a read or write
     * @throws HilosException When the request cannot be answered
     */
    public function testAnOrdinaryHandlerCapturesItsRequestKeyOnlyWhileItRuns(): void
    {
        $inside = [];
        $router = new HttpRouter();
        $router->addRoute(HttpConstants::METHOD_GET, self::HANDLER_PATH,
            static function () use (&$inside): array {
                $inside = Hilos::$ac?->captureSignalMeta() ?? [];
                return ['ok' => true];
            });
        [$client, $peer] = $this->connect(new HttpServer('127.0.0.1', 0), $router);
        $this->send($peer, $this->get(self::HANDLER_PATH));
        $client->read();

        $this->assertSame([HttpConstants::HTTP_OK], $this->statuses($this->receive($peer)));
        $this->assertArrayHasKey(AnalyticsCollector::META_API_REQUEST_KEY, $inside);
        $this->assertMatchesRegularExpression(AnalyticsJournalRecord::SESSION_KEY_PATTERN,
            $inside[AnalyticsCollector::META_API_REQUEST_KEY]);
        $this->assertSame([], Hilos::$ac?->captureSignalMeta());
    }

    /**
     * @throws EnvException When the client or the router cannot read their env values
     * @throws SocketException When a socket of the pair refuses a read or a write
     * @throws HilosException When the client refuses to turn the request into a response
     */
    public function testAProjectRouteOnTheSameAddressReplacesTheAgent(): void
    {
        $router = $this->router();
        $router->addRoute(HttpConstants::METHOD_GET, self::AGENT_PATH, static fn (): array => ['served' => 'by the project']);
        [$client, $peer] = $this->connect(new HttpServer('127.0.0.1', 0), $router);

        $this->send($peer, $this->get(self::AGENT_PATH . '?id=42'));
        $client->read();

        $received = $this->receive($peer);
        $this->assertSame([HttpConstants::HTTP_OK], $this->statuses($received));
        $this->assertStringContainsString('by the project', $received);
        $this->assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testTheRouterSelectsPostHeadersPerAddressAndKeepsTheGetToken(): void
    {
        $router = $this->router();
        $router->addAgentRoute(HttpConstants::METHOD_POST, self::AGENT_PATH, self::AGENT_TYPE, ['X-Label', 'X-Empty', 'X-Optional']);
        $router->addAgentRoute(HttpConstants::METHOD_POST, self::HANDLER_PATH, self::AGENT_TYPE, ['X-Other']);
        $token = str_repeat('a', 32);
        $body = "Import\x00\xff";
        $request = [
            HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_POST,
            HttpConstants::REQUEST_KEY_PATH => self::AGENT_PATH,
            HttpConstants::REQUEST_KEY_HEADERS => [
                'x-label' => 'First',
                'X-Label' => 'Last Value',
                'X-Empty' => '',
                'X-Other' => 'Second address',
                HilosHttpHeaders::HILOS_SESSION_TOKEN => $token,
            ],
            HttpConstants::REQUEST_KEY_BODY => $body,
        ];

        $post = $router->route($request);
        self::assertInstanceOf(ParkedHttpRequest::class, $post);
        self::assertSame($body, $post->request->body);
        self::assertSame(['x-label' => 'Last Value', 'x-empty' => ''], $post->request->headers);
        self::assertNull($post->request->sessionToken);

        $other = $router->route(array_replace($request, [HttpConstants::REQUEST_KEY_PATH => self::HANDLER_PATH]));
        self::assertInstanceOf(ParkedHttpRequest::class, $other);
        self::assertSame(['x-other' => 'Second address'], $other->request->headers);

        $get = $router->route(array_replace($request, [HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_GET]));
        self::assertInstanceOf(ParkedHttpRequest::class, $get);
        self::assertSame($token, $get->request->sessionToken);
        self::assertSame('', $get->request->body);
        self::assertSame([], $get->request->headers);
    }

    public function testTheRouterRefusesAProjectPathTemplateAsAnAgentPostAddress(): void
    {
        $router = new HttpRouter();
        $path = '/_test/items/{item}';
        try {
            $router->addAgentRoute(HttpConstants::METHOD_POST, $path, self::AGENT_TYPE);
            self::fail('Expected the agent route to reject a project path template');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(
                "HTTP route POST {$path} (" . self::AGENT_TYPE . ') must be an exact absolute path',
                $exception->getMessage(),
            );
        }

        self::assertNull($router->agentTypeAt(HttpConstants::METHOD_POST, $path));
        $response = $router->route([HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_POST, HttpConstants::REQUEST_KEY_PATH => $path]);
        self::assertIsArray($response);
        self::assertSame(HttpConstants::HTTP_NOT_FOUND, $response[HttpConstants::RESPONSE_KEY_STATUS]);
    }

    public function testTheRouterMatchesAPostAgentPathLiterallyAndKeepsProjectRoutes(): void
    {
        $router = new HttpRouter();
        $path = '/_test/import.json';
        $router->addAgentRoute(HttpConstants::METHOD_POST, $path, self::AGENT_TYPE);
        $router->addRoute(HttpConstants::METHOD_POST, '/_test/items/{item}', static fn (array $args): string => $args['params'][1]);
        $request = [HttpConstants::REQUEST_KEY_METHOD => HttpConstants::METHOD_POST, HttpConstants::REQUEST_KEY_PATH => $path];

        $parked = $router->route($request);
        self::assertInstanceOf(ParkedHttpRequest::class, $parked);
        self::assertSame('', $parked->request->body);
        self::assertSame(self::AGENT_TYPE, $router->agentTypeAt(HttpConstants::METHOD_POST, $path));
        $similar = $router->route(array_replace($request, [HttpConstants::REQUEST_KEY_PATH => '/_test/import-json']));
        self::assertIsArray($similar);
        self::assertSame(HttpConstants::HTTP_NOT_FOUND, $similar[HttpConstants::RESPONSE_KEY_STATUS]);
        $templated = $router->route(array_replace($request, [HttpConstants::REQUEST_KEY_PATH => '/_test/items/42']));
        self::assertIsArray($templated);
        self::assertSame('42', $templated[HttpConstants::RESPONSE_KEY_BODY]);

        $router->addRoute(HttpConstants::METHOD_POST, $path, static fn (): string => 'Project handler');
        $replaced = $router->route($request);
        self::assertIsArray($replaced);
        self::assertSame('Project handler', $replaced[HttpConstants::RESPONSE_KEY_BODY]);
        self::assertNull($router->agentTypeAt(HttpConstants::METHOD_POST, $path));
    }

    #[DataProvider('invalidAgentHeaderLists')]
    public function testTheRouterRefusesAnInvalidAgentHeaderList(string $method, array $headers): void
    {
        $router = new HttpRouter();
        $this->expectException(InvalidArgumentException::class);
        $router->addAgentRoute($method, self::AGENT_PATH, self::AGENT_TYPE, $headers);
    }

    public static function invalidAgentHeaderLists(): array
    {
        return [
            'map instead of list' => [HttpConstants::METHOD_POST, ['label' => 'X-Label']],
            'integer instead of name' => [HttpConstants::METHOD_POST, [42]],
            'name with a space' => [HttpConstants::METHOD_POST, ['X Label']],
            'wildcard' => [HttpConstants::METHOD_POST, ['X-*']],
            'duplicate under case folding' => [HttpConstants::METHOD_POST, ['X-Label', 'x-label']],
            'cookie' => [HttpConstants::METHOD_POST, [HttpConstants::HEADER_COOKIE]],
            'session token' => [HttpConstants::METHOD_POST, [HilosHttpHeaders::HILOS_SESSION_TOKEN]],
            'GET with a header list' => [HttpConstants::METHOD_GET, ['X-Label']],
        ];
    }

    /**
     * @param list<string> $privateValues Request values that must stay out of the journal
     * @return list<array<string, mixed>> Journal records emitted for completed requests
     */
    private function analyticsRecords(array $privateValues = []): array
    {
        Hilos::$ac?->flush();
        $records = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $signal->signalName->getName());
            $this->assertInstanceOf(AgentSignalData::class, $signal->data);
            $batch = $signal->data->data;
            $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $batch);
            foreach ($batch->lines as $line) {
                foreach ($privateValues as $value) {
                    self::assertStringNotContainsString($value, $line);
                    self::assertStringNotContainsString(base64_encode($value), $line);
                }
                $records[] = (array)json_decode($line, true);
            }
        }
        return $records;
    }

    /**
     * Opens a socket pair and puts an HTTP client of the given server on one end of it.
     *
     * @param HttpServer $server Server that holds the client's parked requests
     * @param ?HttpRouter $router Router to route with, the fixture one when null
     * @return array{HttpClient, Socket} Client, and the peer's end of the pair
     * @throws EnvException When the client or the router cannot read their env values
     */
    private function connect(HttpServer $server, ?HttpRouter $router = null): array
    {
        $pair = [];
        socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
        $this->assertTrue(socket_set_nonblock($pair[0]));
        $this->sockets[] = $pair[0];
        $this->sockets[] = $pair[1];

        $client = new HttpClient($pair[0], server: $server);
        $client->setRouter($router ?? $this->router());

        return [$client, $pair[1]];
    }

    /**
     * @param HttpServer $server Server that holds the client when it parks
     * @param ?string $incoming Input available to the transport, with null for EOF
     * @param string $written Bytes acknowledged by the transport
     * @param ?int $firstWriteBytes Acknowledgment limit for the first write only
     * @return HttpClientParkTestBufferedClient Client with a fixed local read budget
     */
    private function connectBuffered(
        HttpServer $server,
        ?string &$incoming,
        string &$written,
        ?int $firstWriteBytes = null,
    ): HttpClientParkTestBufferedClient {
        $transport = $this->createStub(SocketTransportInterface::class);
        $transport->method('needsHandshake')->willReturn(false);
        $transport->method('isEndOfStream')->willReturnCallback(static function () use (&$incoming): bool {
            return $incoming === null;
        });
        $transport->method('read')->willReturnCallback(static function (int $length) use (&$incoming): string {
            if ($incoming === null) {
                return '';
            }
            $bytes = substr($incoming, 0, $length);
            $incoming = substr($incoming, strlen($bytes));
            return $bytes;
        });
        $transport->method('write')->willReturnCallback(static function (string $bytes) use (&$written, $firstWriteBytes): int {
            if ($written === '' && $firstWriteBytes !== null) {
                $bytes = substr($bytes, 0, $firstWriteBytes);
            }
            $written .= $bytes;
            return strlen($bytes);
        });

        $client = new HttpClientParkTestBufferedClient(new stdClass(), $transport, $server);
        $client->setReadBudget(2 * self::RETAINED_INPUT_LIMIT);
        $client->setRouter($this->router());
        return $client;
    }

    /**
     * @param int $bytes Desired total size of two ordinary report submissions
     * @return string Two complete requests whose body lengths have the same number of digits
     */
    private function reportQueue(int $bytes): string
    {
        $firstBodyBytes = 540_000;
        $firstHead = $this->reportHead($firstBodyBytes);
        $secondBodyBytes = $bytes - 2 * strlen($firstHead) - $firstBodyBytes;
        return $firstHead . str_repeat('a', $firstBodyBytes)
            . $this->reportHead($secondBodyBytes) . str_repeat('b', $secondBodyBytes);
    }

    /**
     * @param int $bodyBytes Size of the report content
     * @return string Head of a report submission
     */
    private function reportHead(int $bodyBytes): string
    {
        return HttpConstants::METHOD_POST . ' ' . self::HANDLER_PATH . ' ' . HttpConstants::HTTP_VERSION . "\r\n"
            . HttpConstants::HEADER_HOST . ": daemon\r\n" . HttpConstants::HEADER_CONTENT_LENGTH . ": {$bodyBytes}\r\n\r\n";
    }

    /** @return string Complete refusal expected after the first response has drained */
    private function retainedInputRefusal(): string
    {
        return "HTTP/1.1 413 Payload Too Large\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: 29\r\n\r\n"
            . '{"error":"Payload Too Large"}';
    }

    /**
     * One address an agent answers, one a handler does.
     *
     * @param bool $installationAddressRequired Whether it answers only at https://example.org, as the daemon's does
     * @return HttpRouter Router fixture
     * @throws EnvException When the router cannot read the session cookie name
     */
    private function router(bool $installationAddressRequired = false): HttpRouter
    {
        $router = new HttpRouter($installationAddressRequired);
        $router->addAgentRoute(HttpConstants::METHOD_GET, self::AGENT_PATH, self::AGENT_TYPE);
        $router->addAgentRoute(HttpConstants::METHOD_POST, self::AGENT_PATH, self::AGENT_TYPE, ['X-Label', 'X-Empty', '0']);
        $router->addRoute(HttpConstants::METHOD_GET, self::HANDLER_PATH, static fn (): array => ['echo' => 'ok']);

        return $router;
    }

    /**
     * Takes the one HTTP_REQUEST the client queued, asserting its envelope.
     *
     * @return HttpRequestDTO Request handed to the agent
     */
    private function takeRequest(): HttpRequestDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        $this->assertInstanceOf(SignalDTO::class, $signal);
        $this->assertSame(SignalTypeConstants::HTTP_REQUEST, $signal->signalType->getType());
        $this->assertSame(SignalSource::DAEMON, $signal->signalSource->getSource());
        $this->assertInstanceOf(HttpRequestDTO::class, $signal->data);
        $this->assertSame("{$signal->data->method} {$signal->data->path}", $signal->signalName->getName());

        return $signal->data;
    }

    /**
     * Serializes a GET request.
     *
     * @param string $target Path and query string
     * @param string $extraHeaders Header lines to add, each ending in CRLF
     * @param string $host Host the client was set up with
     * @return string Raw request
     */
    private function get(string $target, string $extraHeaders = '', string $host = 'daemon'): string
    {
        return "GET {$target} HTTP/1.1\r\nHost: {$host}\r\n{$extraHeaders}\r\n";
    }

    /**
     * @param int $bodyBytes Declared size of the POST body
     * @param string $extraHeaders Header lines to add, each ending in CRLF
     * @return string Raw head of a POST to the fixture agent
     */
    private function postHead(int $bodyBytes, string $extraHeaders = ''): string
    {
        return 'POST ' . self::AGENT_PATH . " HTTP/1.1\r\nHost: daemon\r\nContent-Length: {$bodyBytes}\r\n{$extraHeaders}\r\n";
    }

    /**
     * Writes raw bytes from the peer's end.
     *
     * @param Socket $peer Peer's end of the pair
     * @param string $bytes Bytes to write
     */
    private function send(Socket $peer, string $bytes): void
    {
        $this->assertSame(strlen($bytes), socket_write($peer, $bytes));
    }

    /**
     * Reads everything the client has written to the peer so far, without waiting for more.
     *
     * @param Socket $peer Peer's end of the pair
     * @return string Bytes received, empty when the client wrote nothing
     */
    private function receive(Socket $peer): string
    {
        $received = '';
        while (true) {
            $read = [$peer];
            $write = null;
            $except = null;
            if (socket_select($read, $write, $except, 0) !== 1) {
                return $received;
            }
            $chunk = socket_read($peer, self::PEER_READ_BYTES, PHP_BINARY_READ);
            if ($chunk === false || $chunk === '') {
                return $received;
            }
            $received .= $chunk;
        }
    }

    /**
     * Status codes of the responses in the received bytes, in the order they were sent.
     *
     * @param string $received Bytes the peer received
     * @return list<int> Status codes
     */
    private function statuses(string $received): array
    {
        preg_match_all('#HTTP/1\.1 (\d{3}) #', $received, $matches);

        return array_map(intval(...), $matches[1]);
    }
}

/** Local fixture for comparing the retained HTTP input before and after a portion is processed. */
final class HttpClientParkTestBufferedClient extends HttpClient
{
    public int $now = 0;

    /** @param int $bytes Maximum bytes collected by one read from the local transport */
    public function setReadBudget(int $bytes): void
    {
        $this->readBufferSize = $bytes;
    }

    /** @return int Bytes kept in the client input buffer */
    public function bufferedBytes(): int
    {
        return strlen($this->readBuffer);
    }

    /** @return string Blank: the client stands on no socket, so it has no peer to name */
    protected function getClientIp(): string
    {
        return '';
    }

    protected function requestHeadNowMs(): int
    {
        return $this->now;
    }
}

/**
 * Master seam double that remembers which parked requests were given up on.
 */
final class HttpClientParkTestAbandonedSink implements AbandonedCommandSink
{
    /** @var list<string> Correlation ids reported abandoned, in order */
    public array $abandoned = [];

    /** @inheritDoc */
    public function onAgentCommandAbandoned(string $correlationId, string $attemptId): void
    {
        throw new LogicException('HTTP socket emitted an agent command cancellation');
    }

    /**
     * @param string $correlationId Correlation id nobody is waiting on any more
     */
    public function onCommandAbandoned(string $correlationId): void
    {
        $this->abandoned[] = $correlationId;
    }
}
