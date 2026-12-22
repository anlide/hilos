<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\SocketConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDaemonClient;
use Hilos\Socket\Worker\WorkerDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The two frames of an agent-answered HTTP address, HTTP_REQUEST and HTTP_REPLY, across the wire.
 *
 * POST bodies and selected header values, as well as file replies, must survive JSON
 * serialization byte for byte.
 */
final class HttpAgentRouteDtoTest extends TestCase
{
    /** @var string Correlation id the fixtures carry */
    private const string CORRELATION_ID = '0123456789abcdef0123456789abcdef';

    /**
     * @throws InvalidFormatException When the request refuses its own wire payload
     */
    public function testARequestComesBackAsItLeft(): void
    {
        $request = $this->request('node-b');
        $wire = [
            'correlationId' => self::CORRELATION_ID,
            'method' => HttpConstants::METHOD_GET,
            'path' => '/_test/file',
            'query' => ['id' => '42', 7 => 'numeric key'],
            'sessionToken' => str_repeat('a', 32),
            'originNodeId' => 'node-b',
        ];

        $restored = HttpRequestDTO::fromJson($request->toJson());

        $this->assertSame($wire, $request->toArray());
        $this->assertSame($wire, $restored->toArray());
        $this->assertEquals($request, $restored);
        $this->assertSame('', $restored->body);
        $this->assertSame([], $restored->headers);
    }

    /**
     * @throws InvalidFormatException When the request refuses its own wire payload
     */
    public function testARequestWithoutASessionOffAClusterComesBackWithBothNulls(): void
    {
        $request = new HttpRequestDTO(self::CORRELATION_ID, HttpConstants::METHOD_GET, '/_test/file', [], null, null);

        $restored = HttpRequestDTO::fromJson($request->toJson());

        $this->assertNull($restored->sessionToken);
        $this->assertNull($restored->originNodeId);
        $this->assertSame([], $restored->query);
    }

    public function testARequestWhoseQueryIsNotAMapOfStringsIsRefused(): void
    {
        $payload = $this->request(null)->toArray();
        $payload[HttpRequestDTO::FIELD_QUERY] = ['id' => ['1', '2']];

        $this->expectException(InvalidFormatException::class);

        HttpRequestDTO::fromArray($payload);
    }

    public function testARequestWithoutAPathIsRefused(): void
    {
        $payload = $this->request(null)->toArray();
        unset($payload[HttpRequestDTO::FIELD_PATH]);

        $this->expectException(InvalidFormatException::class);

        HttpRequestDTO::fromArray($payload);
    }

    public function testPostHasAnExactWireShapeEvenWhenItsBodyAndHeadersAreEmpty(): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $request = new HttpRequestDTO(
            correlationId: self::CORRELATION_ID,
            method: HttpConstants::METHOD_POST,
            path: '/_test/submit',
            query: ['id' => '42'],
            sessionToken: null,
            originNodeId: 'node-b',
            body: $bytes,
            headers: ['x-binary' => "\x00\xff/", 'x-empty' => '', '0' => 'zero', '01' => 'x'],
        );
        $empty = new HttpRequestDTO(self::CORRELATION_ID, HttpConstants::METHOD_POST, '/_test/submit', ['id' => '42'], null, 'node-b');
        $wire = [
            'correlationId' => self::CORRELATION_ID,
            'method' => HttpConstants::METHOD_POST,
            'path' => '/_test/submit',
            'query' => ['id' => '42'],
            'sessionToken' => null,
            'originNodeId' => 'node-b',
        ];

        $this->assertSame($wire + ['body' => base64_encode($bytes)], array_diff_key($request->toArray(), ['headers' => true]));
        $this->assertEquals(
            (object) ['x-binary' => 'AP8v', 'x-empty' => '', '0' => 'emVybw==', '01' => 'eA=='],
            json_decode($request->toJson())->headers,
        );
        $this->assertSame($wire + ['body' => ''], array_diff_key($empty->toArray(), ['headers' => true]));
        $this->assertStringContainsString('"headers":{}', $empty->toJson());
        $this->assertSame(get_object_vars($request), get_object_vars(HttpRequestDTO::fromJson($request->toJson())));
        $this->assertSame(get_object_vars($empty), get_object_vars(HttpRequestDTO::fromJson($empty->toJson())));
    }

    /**
     * @param array<string, mixed> $postFields Fields provided for the POST body and headers
     * @param string $reason Full refusal message
     */
    #[DataProvider('malformedPostFields')]
    public function testMalformedPostFieldsAreRefused(array $postFields, string $reason): void
    {
        $payload = $this->request('node-b')->toArray() + $postFields;
        $payload['method'] = HttpConstants::METHOD_POST;

        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessageMatches('/\A' . preg_quote($reason, '/') . '\z/');

        HttpRequestDTO::fromArray($payload);
    }

    /** @return array<string, array{array<string, mixed>, string}> Mistyped or incomplete POST fields and their fixed reasons */
    public static function malformedPostFields(): array
    {
        return [
            'missing body' => [['headers' => (object) []], 'Payload carries no string under key body'],
            'missing headers' => [['body' => ''], 'Payload carries no object under key headers'],
            'wrong body type' => [['body' => [], 'headers' => (object) []], 'Payload carries no string under key body'],
            'wrong headers type' => [['body' => '', 'headers' => ''], 'Payload carries no object under key headers'],
            'wrong header value type' => [
                ['body' => '', 'headers' => (object) ['x-test' => 42]], 'Payload carries no map of strings under key headers',
            ],
            'header list' => [['body' => '', 'headers' => ['eA==']], 'Payload carries no object under key headers'],
            'mixed-case name' => [
                ['body' => '', 'headers' => (object) ['X-Test' => 'eA==']], 'Payload carries an invalid header name under key headers',
            ],
            'empty name' => [['body' => '', 'headers' => (object) ['' => 'eA==']], 'Payload carries an invalid header name under key headers'],
            'space in name' => [
                ['body' => '', 'headers' => (object) ['x test' => 'eA==']], 'Payload carries an invalid header name under key headers',
            ],
            'body sent as plain text' => [
                ['body' => 'plain text.', 'headers' => (object) []], 'Payload carries an invalid base64 value under key body',
            ],
            'header sent as plain text' => [
                ['body' => '', 'headers' => (object) ['x-test' => 'plain text.']],
                'Payload carries an invalid base64 value under key headers',
            ],
        ];
    }

    public function testAJsonHeaderListIsRefusedEvenThoughItsKeysWouldBeValidNames(): void
    {
        $payload = $this->request('node-b')->toArray();
        $payload['method'] = HttpConstants::METHOD_POST;
        $payload['body'] = '';
        $payload['headers'] = ['eA=='];

        $this->expectException(InvalidFormatException::class);
        $this->expectExceptionMessageMatches('/\APayload carries no object under key headers\z/');

        HttpRequestDTO::fromJson(json_encode($payload));
    }

    /** @return iterable<string, array{string, string, array<int|string, string>}> Request shapes to carry through each envelope */
    public static function requestShapes(): iterable
    {
        yield 'old GET' => [HttpConstants::METHOD_GET, '', []];
        yield 'empty POST' => [HttpConstants::METHOD_POST, '', []];
        yield 'zero alone' => [HttpConstants::METHOD_POST, 'test', ['0' => '']];

        $bytes = implode('', array_map(chr(...), range(0, 255)));
        yield 'POST at the body limit' => [
            HttpConstants::METHOD_POST,
            str_pad($bytes, 1_048_576, "\xff"),
            [
                strtolower(HttpConstants::HEADER_CONTENT_TYPE) => HttpConstants::CONTENT_TYPE_OCTET_STREAM,
                'x-binary' => "\x00\xff/",
                'x-empty' => '',
                '0' => 'zero',
                '01' => 'leading zero',
            ],
        ];
    }

    #[DataProvider('requestShapes')]
    public function testRequestSurvivesSignalWorkerAndPeerEnvelopes(string $method, string $body, array $headers): void
    {
        $request = new HttpRequestDTO(
            correlationId: self::CORRELATION_ID,
            method: $method,
            path: '/_test/submit',
            query: ['id' => '42', "\0note" => 'a/b "quoted"'],
            sessionToken: $method === HttpConstants::METHOD_GET ? str_repeat('a', 32) : null,
            originNodeId: 'connection-node',
            body: $body,
            headers: $headers,
        );
        $signal = new SignalDTO(
            new SignalSource(SignalSource::DAEMON),
            new SignalType(SignalTypeConstants::HTTP_REQUEST),
            new SignalName($request->method . ' ' . $request->path),
            $request,
        );

        $toWorkerLine = (new DaemonAgentMessageDTO('receiving-agent', $signal))->toJson() . "\n";
        $toDaemonLine = WorkerDaemonClient::encodeLine(new WorkerAgentMessageDTO('sending-agent', $signal));
        $this->assertLessThan(SocketConstants::MAX_AGENT_SIGNAL_BYTES, strlen($toWorkerLine));
        $this->assertLessThan(SocketConstants::MAX_AGENT_SIGNAL_BYTES, strlen($toDaemonLine));

        $toWorker = WorkerDTO::factoryWorkerDTO($toWorkerLine);
        $toDaemon = WorkerDTO::factoryWorkerDTO($toDaemonLine);
        $peer = PeerDTO::fromWire(new PeerSignalDTO('sending-node', 'receiving-node', 'test_agent', '17', $signal)->toJson());

        $this->assertInstanceOf(DaemonAgentMessageDTO::class, $toWorker);
        $this->assertSame('receiving-agent', $toWorker->agentId);
        $this->assertNull($toWorker->deliveryId);
        $this->assertNull($toWorker->deadlineAtMs);
        $this->assertInstanceOf(WorkerAgentMessageDTO::class, $toDaemon);
        $this->assertSame('sending-agent', $toDaemon->agentId);
        $this->assertNull($toDaemon->sendId);
        $this->assertInstanceOf(PeerSignalDTO::class, $peer);
        $this->assertSame('sending-node', $peer->originNodeId);
        $this->assertSame('receiving-node', $peer->targetNodeId);
        $this->assertSame('test_agent', $peer->agentType);
        $this->assertSame('17', $peer->agentIndex);

        $original = HttpRequestDTO::fromJson($request->toJson());
        $this->assertSame(get_object_vars($request), get_object_vars($original));
        $roundtrips = [
            SignalDTO::fromArray($signal->toArray()),
            $toWorker->signal,
            $toDaemon->signal,
            DaemonAgentMessageDTO::fromJson($toWorkerLine)->signal,
            WorkerAgentMessageDTO::fromJson($toDaemonLine)->signal,
            $peer->signal,
        ];
        foreach ($roundtrips as $restored) {
            $this->assertSame(SignalSource::DAEMON, $restored->signalSource->getSource());
            $this->assertSame(SignalTypeConstants::HTTP_REQUEST, $restored->signalType->getType());
            $this->assertSame($method . ' /_test/submit', $restored->signalName->getName());
            $this->assertInstanceOf(HttpRequestDTO::class, $restored->data);
            $this->assertSame(get_object_vars($request), get_object_vars($restored->data));
        }
    }

    /**
     * @throws InvalidFormatException When the reply refuses its own wire payload
     */
    public function testEveryByteOfABinaryBodySurvivesTheWire(): void
    {
        $bytes = implode('', array_map(chr(...), range(0, 255)));
        $reply = HttpReplyDTO::response($this->request('node-b'), HttpConstants::HTTP_OK, [
            HttpConstants::HEADER_CONTENT_TYPE => 'image/png',
        ], $bytes);

        $restored = HttpReplyDTO::fromJson($reply->toJson());

        $this->assertSame($bytes, $restored->body);
        $this->assertEquals($reply, $restored);
    }

    public function testABodyThatIsNotBase64IsRefused(): void
    {
        $payload = HttpReplyDTO::response($this->request(null), HttpConstants::HTTP_OK, [], 'x')->toArray();
        $payload[HttpReplyDTO::FIELD_BODY] = 'not base64!';

        $this->expectException(InvalidFormatException::class);

        HttpReplyDTO::fromArray($payload);
    }

    public function testAReplyWhoseHeadersAreNotAMapOfStringsIsRefused(): void
    {
        $payload = HttpReplyDTO::response($this->request(null), HttpConstants::HTTP_OK, [], '')->toArray();
        $payload[HttpReplyDTO::FIELD_HEADERS] = [HttpConstants::HEADER_CONTENT_LENGTH => 12];

        $this->expectException(InvalidFormatException::class);

        HttpReplyDTO::fromArray($payload);
    }

    public function testARefusalNamesItsStatusInJsonAndForbidsTheCache(): void
    {
        $refusal = HttpReplyDTO::refusal($this->request('node-b'), HttpConstants::HTTP_SERVICE_UNAVAILABLE);

        $this->assertSame(self::CORRELATION_ID, $refusal->correlationId);
        $this->assertSame('node-b', $refusal->originNodeId);
        $this->assertSame(HttpConstants::HTTP_SERVICE_UNAVAILABLE, $refusal->status);
        $this->assertSame('{"error":"Service Unavailable"}', $refusal->body);
        $this->assertSame([
            HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
            HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE,
        ], $refusal->headers);
    }

    /**
     * A request routed to an agent, as the router builds it.
     *
     * @param ?string $originNodeId Node holding the connection, null off a cluster
     * @return HttpRequestDTO Request fixture
     */
    private function request(?string $originNodeId): HttpRequestDTO
    {
        return new HttpRequestDTO(
            correlationId: self::CORRELATION_ID,
            method: HttpConstants::METHOD_GET,
            path: '/_test/file',
            query: ['id' => '42', '7' => 'numeric key'],
            sessionToken: str_repeat('a', 32),
            originNodeId: $originNodeId,
        );
    }
}
