<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Mcp\Protocol\McpHttpHeader;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpServerInfo;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** The 2025-11-25 exchange of the Site MCP server: initialize, notifications/initialized, ping and what follows them. */
final class SiteMcpInitializeTest extends TestCase
{
    /** @return iterable<string, array{SiteMcpFixtureRequest, string}> Request and its id in the answer's bytes */
    public static function openingRequests(): iterable
    {
        yield 'no version header' => [SiteMcpFixtureRequest::initialize(), '1'];
        yield 'zero id' => [SiteMcpFixtureRequest::initialize(id: 0), '0'];
        yield 'text id' => [SiteMcpFixtureRequest::initialize(id: 'init-1'), '"init-1"'];
        yield 'id of digits' => [SiteMcpFixtureRequest::initialize(id: '7'), '"7"'];
        yield 'version header that repeats the proposal' => [
            SiteMcpFixtureRequest::initialize()->withHeader(McpHttpHeader::PROTOCOL_VERSION, '2025-11-25'),
            '1',
        ];
        yield 'method header that repeats the method' => [
            SiteMcpFixtureRequest::initialize()->withHeader(McpHttpHeader::METHOD, 'initialize'),
            '1',
        ];
        yield 'modern revision proposed' => [SiteMcpFixtureRequest::initialize('2026-07-28'), '1'];
        yield 'modern revision proposed and repeated in the metadata' => [
            SiteMcpFixtureRequest::initialize()->withParams(
                SiteMcpFixtureRequest::introduction('2026-07-28') + ['_meta' => SiteMcpFixtureRequest::meta('2026-07-28')],
            ),
            '1',
        ];
        yield 'earlier revision proposed' => [SiteMcpFixtureRequest::initialize('2024-11-05'), '1'];
        yield 'unknown revision proposed' => [SiteMcpFixtureRequest::initialize('next'), '1'];
        yield 'client that says more about itself' => [
            SiteMcpFixtureRequest::initialize()->withParams([
                'capabilities' => ['roots' => ['listChanged' => true]],
                'clientInfo' => ['name' => 'Example', 'version' => '1.0', 'title' => 'Example client'],
            ] + SiteMcpFixtureRequest::introduction()),
            '1',
        ];
    }

    #[DataProvider('openingRequests')]
    public function testInitializeSelectsTheNegotiatedRevision(SiteMcpFixtureRequest $request, string $id): void
    {
        self::assertAnswered(
            '{"jsonrpc":"2.0","id":' . $id . ',"result":{"protocolVersion":"2025-11-25","capabilities":{"tools":{}},'
            . '"serverInfo":{"name":"hilos","version":"' . McpServerInfo::describe()['version'] . '"}}}',
            $request->answerFrom(new SiteMcpFixtureAgent()),
        );
    }

    public function testBothRevisionsDescribeTheSameServer(): void
    {
        $agent = new SiteMcpFixtureAgent();
        $initialized = json_decode(SiteMcpFixtureRequest::initialize()->answerFrom($agent)->body, flags: JSON_THROW_ON_ERROR)->result;
        $discovered = json_decode(
            SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER)->answerFrom($agent)->body,
            flags: JSON_THROW_ON_ERROR,
        )->result;

        self::assertInstanceOf(stdClass::class, $initialized->capabilities);
        self::assertEquals($discovered->capabilities, $initialized->capabilities);
        self::assertEquals($discovered->_meta->{McpMetaKey::SERVER_INFO}, $initialized->serverInfo);
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest, int}> Request and the code of its refusal */
    public static function refusedRequests(): iterable
    {
        $initialize = SiteMcpFixtureRequest::initialize();
        $introduction = SiteMcpFixtureRequest::introduction();

        yield 'initialize without params' => [$initialize->withBody('{"jsonrpc":"2.0","id":1,"method":"initialize"}'), -32602];
        yield 'initialize with params as a list' => [$initialize->withParams([]), -32602];
        yield 'no proposed version' => [$initialize->withParams(array_diff_key($introduction, ['protocolVersion' => true])), -32602];
        yield 'empty proposed version' => [$initialize->withParams(['protocolVersion' => ''] + $introduction), -32602];
        yield 'proposed version as a number' => [$initialize->withParams(['protocolVersion' => 2025] + $introduction), -32602];
        yield 'no capabilities' => [$initialize->withParams(array_diff_key($introduction, ['capabilities' => true])), -32602];
        yield 'capabilities as a list' => [$initialize->withParams(['capabilities' => []] + $introduction), -32602];
        yield 'no client info' => [$initialize->withParams(array_diff_key($introduction, ['clientInfo' => true])), -32602];
        yield 'client info as a list' => [$initialize->withParams(['clientInfo' => []] + $introduction), -32602];
        yield 'client without a name' => [$initialize->withParams(['clientInfo' => ['version' => '1.0']] + $introduction), -32602];
        yield 'client without a version' => [$initialize->withParams(['clientInfo' => ['name' => 'Example']] + $introduction), -32602];
        yield 'client version as a number' => [
            $initialize->withParams(['clientInfo' => ['name' => 'Example', 'version' => 1]] + $introduction),
            -32602,
        ];
        yield 'version header beside another proposal' => [
            SiteMcpFixtureRequest::initialize('2026-07-28')->withHeader(McpHttpHeader::PROTOCOL_VERSION, '2025-11-25'),
            -32020,
        ];
        yield 'initialize under another method header' => [$initialize->withHeader(McpHttpHeader::METHOD, 'ping'), -32020];
        yield 'another version in the metadata than proposed' => [
            $initialize->withParams($introduction + ['_meta' => SiteMcpFixtureRequest::meta('2026-07-28')]),
            -32020,
        ];
        yield 'ping with params as a list' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING, []), -32602];
        yield 'ping with null params' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING)->withParams(null), -32602];
        yield 'tool list with params as a list' => [SiteMcpFixtureRequest::negotiated('tools/list', []), -32602];
        yield 'tool call without params' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_CALL), -32602];
        yield 'tool call without a name' => [
            SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_CALL, ['arguments' => new stdClass()]),
            -32602,
        ];
        yield 'tool name as a number' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_CALL, ['name' => 7]), -32602];
    }

    #[DataProvider('refusedRequests')]
    public function testRefusesARequestThatIsIncompleteOrContradictsItself(SiteMcpFixtureRequest $request, int $code): void
    {
        self::assertRefused(400, $code, 1, $request->answerFrom(new SiteMcpFixtureAgent()));
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest, int}> Notification and the status of its empty answer */
    public static function notifications(): iterable
    {
        $initialized = SiteMcpFixtureRequest::initialized();
        $version = McpHttpHeader::PROTOCOL_VERSION;

        yield 'no params' => [$initialized, 202];
        yield 'empty params' => [$initialized->withParams(new stdClass()), 202];
        yield 'headers and metadata that repeat it' => [
            $initialized->withHeader(McpHttpHeader::METHOD, 'notifications/initialized')
                ->withParams(['_meta' => [McpMetaKey::PROTOCOL_VERSION => '2025-11-25']]),
            202,
        ];
        yield 'no version header' => [$initialized->withoutHeader($version), 400];
        yield 'empty version header' => [$initialized->withHeader($version, ''), 400];
        yield 'modern version header' => [$initialized->withHeader($version, McpProtocolVersion::REVISION_2026_07_28), 400];
        yield 'earlier version header' => [$initialized->withHeader($version, '2025-06-18'), 400];
        yield 'another method header' => [$initialized->withHeader(McpHttpHeader::METHOD, 'initialize'), 400];
        yield 'another version in the metadata' => [$initialized->withParams(['_meta' => SiteMcpFixtureRequest::meta('2026-07-28')]), 400];
        yield 'params as a list' => [$initialized->withParams([]), 400];
        yield 'null params' => [$initialized->withParams(null), 400];
    }

    #[DataProvider('notifications')]
    public function testANotificationIsAnsweredByItsStatusAlone(SiteMcpFixtureRequest $request, int $status): void
    {
        $reply = $request->answerFrom(new SiteMcpFixtureAgent());

        self::assertSame($status, $reply->status);
        self::assertSame(['Cache-Control' => 'no-store'], $reply->headers);
        self::assertSame('', $reply->body);
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest}> notifications/initialized sent as if it were a request */
    public static function notificationsWithAnId(): iterable
    {
        foreach (['number' => '1', 'text' => '"ready"', 'null' => 'null'] as $name => $id) {
            yield $name => [
                SiteMcpFixtureRequest::initialized()
                    ->withBody('{"jsonrpc":"2.0","id":' . $id . ',"method":"notifications/initialized"}'),
            ];
        }
        yield 'number and the modern version header' => [
            SiteMcpFixtureRequest::modern(McpRpcMethod::INITIALIZED),
        ];
    }

    #[DataProvider('notificationsWithAnId')]
    public function testANotificationMustNotHaveAnId(SiteMcpFixtureRequest $request): void
    {
        self::assertRefused(400, -32600, null, $request->answerFrom(new SiteMcpFixtureAgent()));
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest, string}> Ping and its id in the answer's bytes */
    public static function pings(): iterable
    {
        yield 'text id' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING, id: 'p'), '"p"'];
        yield 'zero id' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING, id: 0), '0'];
        yield 'params' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING, ['_meta' => ['progressToken' => 'p-1']]), '1'];
        yield 'headers and metadata that repeat it' => [
            SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING, ['_meta' => [McpMetaKey::PROTOCOL_VERSION => '2025-11-25']])
                ->withHeader(McpHttpHeader::METHOD, 'ping'),
            '1',
        ];
    }

    #[DataProvider('pings')]
    public function testPingIsAnsweredWithAnEmptyObject(SiteMcpFixtureRequest $request, string $id): void
    {
        self::assertAnswered('{"jsonrpc":"2.0","id":' . $id . ',"result":{}}', $request->answerFrom(new SiteMcpFixtureAgent()));
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest}> List requests after negotiation */
    public static function toolLists(): iterable
    {
        yield 'no params' => [SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_LIST)];
        yield 'with a name header' => [
            SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_LIST)->withHeader(McpHttpHeader::NAME, 'find_product'),
        ];
    }

    #[DataProvider('toolLists')]
    public function testTheNegotiatedListContainsTools(SiteMcpFixtureRequest $request): void
    {
        $reply = $request->answerFrom(new SiteMcpFixtureAgent());
        self::assertSame(200, $reply->status);
        $result = json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR)['result'];
        self::assertSame(['tools'], array_keys($result));
        self::assertSame(['find_operation', 'run_read', 'run_change', 'run_delete'], array_column($result['tools'], 'name'));
    }

    public function testTheNegotiatedListRefusesACursor(): void
    {
        $request = SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_LIST, ['cursor' => 'next']);
        self::assertRefused(400, -32602, 1, $request->answerFrom(new SiteMcpFixtureAgent()));
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest}> Calls with or without a matching name header */
    public static function toolCalls(): iterable
    {
        $call = SiteMcpFixtureRequest::negotiated(McpRpcMethod::TOOLS_CALL, ['name' => 'find_operation', 'arguments' => ['query' => '']]);

        yield 'without name header' => [$call];
        yield 'with Base64 name header' => [$call->withHeader(McpHttpHeader::NAME, '=?base64?' . base64_encode('find_operation') . '?=')];
    }

    #[DataProvider('toolCalls')]
    public function testTheNegotiatedCallReachesTheSearch(SiteMcpFixtureRequest $request): void
    {
        self::assertAnswered(
            '{"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"{\"operations\":[]}"}],'
            . '"structuredContent":{"operations":[]},"isError":false}}',
            $request->answerFrom(new SiteMcpFixtureAgent()),
        );
    }

    public function testAnUnknownMethodInTheNegotiatedExchangeIsRefused(): void
    {
        $request = SiteMcpFixtureRequest::negotiated('resources/list');
        self::assertRefused(404, -32601, 1, $request->answerFrom(new SiteMcpFixtureAgent()));
    }

    public function testTheTwoExchangesDoNotAffectEachOther(): void
    {
        $agent = new SiteMcpFixtureAgent();
        $exchange = [
            SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER),
            SiteMcpFixtureRequest::initialize(),
            SiteMcpFixtureRequest::modern('tools/list'),
            SiteMcpFixtureRequest::initialized(),
            SiteMcpFixtureRequest::negotiated(McpRpcMethod::PING),
            SiteMcpFixtureRequest::initialize('2026-07-28', 2),
        ];
        $alone = array_map(static fn(SiteMcpFixtureRequest $request): HttpReplyDTO => $request->answerFrom(new SiteMcpFixtureAgent()), $exchange);

        self::assertSame([200, 200, 200, 202, 200, 200], array_column($alone, 'status'));
        foreach ([$exchange, array_reverse($exchange, true)] as $order) {
            foreach ($order as $position => $request) {
                self::assertEquals($alone[$position], $request->answerFrom($agent));
            }
        }
    }

    /**
     * @param string $body Expected bytes of the answer
     * @param HttpReplyDTO $reply Reply to check
     */
    private static function assertAnswered(string $body, HttpReplyDTO $reply): void
    {
        self::assertSame($body, $reply->body);
        self::assertSame(200, $reply->status);
        self::assertSame(['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], $reply->headers);
    }

    /**
     * @param int $status Expected HTTP status
     * @param int $code Expected JSON-RPC error code
     * @param int|null $id Expected request id, or null when the answer must have no id member
     * @param HttpReplyDTO $reply Reply to check
     */
    private static function assertRefused(int $status, int $code, ?int $id, HttpReplyDTO $reply): void
    {
        self::assertSame($status, $reply->status);
        self::assertSame(['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], $reply->headers);

        $answer = json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR);
        $message = $answer['error']['message'];
        self::assertNotSame('', $message);
        self::assertSame(
            ['jsonrpc' => '2.0'] + ($id === null ? [] : ['id' => $id]) + ['error' => ['code' => $code, 'message' => $message]],
            $answer,
        );
    }
}
