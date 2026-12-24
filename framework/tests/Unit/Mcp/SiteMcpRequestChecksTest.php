<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Mcp\Protocol\McpHttpHeader;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** What the Site MCP server tells a client whose request does not follow the 2026-07-28 revision. */
final class SiteMcpRequestChecksTest extends TestCase
{
    /** Revision of a client that was not updated yet. */
    private const string EARLIER_VERSION = '2025-11-25';

    /** @return iterable<string, array{string}> Bodies that are not JSON */
    public static function unreadableBodies(): iterable
    {
        yield 'empty' => [''];
        yield 'cut off' => ['{"jsonrpc":"2.0","id":1,"method":"server/disc'];
        yield 'form fields' => ['method=server%2Fdiscover&id=1'];
    }

    #[DataProvider('unreadableBodies')]
    public function testRefusesABodyThatIsNotJson(string $body): void
    {
        self::assertRefused(400, -32700, null, self::discover()->withBody($body)->answerFrom(new SiteMcpFixtureAgent()));
    }

    /** @return iterable<string, array{string}> JSON that is not one JSON-RPC request */
    public static function otherMessages(): iterable
    {
        yield 'batch' => ['[{"jsonrpc":"2.0","id":1,"method":"server/discover"}]'];
        yield 'number' => ['1'];
        yield 'null' => ['null'];
        yield 'no JSON-RPC version' => ['{"id":1,"method":"server/discover"}'];
        yield 'JSON-RPC version as a number' => ['{"jsonrpc":2.0,"id":1,"method":"server/discover"}'];
        yield 'no method' => ['{"jsonrpc":"2.0","id":1}'];
        yield 'method as a number' => ['{"jsonrpc":"2.0","id":1,"method":7}'];
        yield 'notification' => ['{"jsonrpc":"2.0","method":"notifications/initialized"}'];
        yield 'null id' => ['{"jsonrpc":"2.0","id":null,"method":"server/discover"}'];
        yield 'fractional id' => ['{"jsonrpc":"2.0","id":1.5,"method":"server/discover"}'];
        yield 'result beside the method' => ['{"jsonrpc":"2.0","id":1,"method":"server/discover","result":null}'];
        yield 'error beside the method' => ['{"jsonrpc":"2.0","id":1,"method":"server/discover","error":null}'];
    }

    #[DataProvider('otherMessages')]
    public function testRefusesAMessageThatIsNotOneRequest(string $body): void
    {
        self::assertRefused(400, -32600, null, self::discover()->withBody($body)->answerFrom(new SiteMcpFixtureAgent()));
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest, string}> Request and the header it lacks */
    public static function requestsWithoutAHeader(): iterable
    {
        yield 'no version' => [self::discover()->withoutHeader(McpHttpHeader::PROTOCOL_VERSION), 'MCP-Protocol-Version'];
        yield 'empty version' => [self::discover()->withHeader(McpHttpHeader::PROTOCOL_VERSION, ''), 'MCP-Protocol-Version'];
        yield 'no method' => [self::discover()->withoutHeader(McpHttpHeader::METHOD), 'Mcp-Method'];
        yield 'empty method' => [self::discover()->withHeader(McpHttpHeader::METHOD, ''), 'Mcp-Method'];
        yield 'no tool name' => [self::callTool('find_product')->withoutHeader(McpHttpHeader::NAME), 'Mcp-Name'];
        yield 'empty tool name' => [self::callTool('find_product')->withHeader(McpHttpHeader::NAME, ''), 'Mcp-Name'];
    }

    #[DataProvider('requestsWithoutAHeader')]
    public function testNamesTheMissingHeaderAndTheSupportedVersions(SiteMcpFixtureRequest $request, string $header): void
    {
        $error = self::assertRefused(400, -32020, 1, $request->answerFrom(new SiteMcpFixtureAgent()));

        self::assertSame("The {$header} header is required. Supported protocol versions: 2026-07-28.", $error['message']);
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest}> Requests whose params lack a required field */
    public static function requestsWithIncompleteParameters(): iterable
    {
        $version = [McpMetaKey::PROTOCOL_VERSION => McpProtocolVersion::REVISION_2026_07_28];
        $capabilities = [McpMetaKey::CLIENT_CAPABILITIES => new stdClass()];

        yield 'no params' => [self::discover()->withBody('{"jsonrpc":"2.0","id":1,"method":"server/discover"}')];
        yield 'params as a list' => [self::discover()->withParams([])];
        yield 'no _meta' => [self::discover()->withParams(new stdClass())];
        yield '_meta as a list' => [self::discover()->withParams(['_meta' => []])];
        yield 'no version' => [self::discover()->withParams(['_meta' => $capabilities])];
        yield 'empty version' => [self::discover()->withParams(['_meta' => SiteMcpFixtureRequest::meta('')])];
        yield 'version as a number' => [self::discover()->withParams(['_meta' => [McpMetaKey::PROTOCOL_VERSION => 2026] + $capabilities])];
        yield 'no client capabilities' => [self::discover()->withParams(['_meta' => $version])];
        yield 'client capabilities as a list' => [
            self::discover()->withParams(['_meta' => $version + [McpMetaKey::CLIENT_CAPABILITIES => []]]),
        ];
        yield 'tool call without a name' => [self::callTool('find_product')->withParams(['_meta' => SiteMcpFixtureRequest::meta()])];
        yield 'tool name as a number' => [
            self::callTool('7')->withParams(['name' => 7, '_meta' => SiteMcpFixtureRequest::meta()]),
        ];
    }

    #[DataProvider('requestsWithIncompleteParameters')]
    public function testRefusesIncompleteParameters(SiteMcpFixtureRequest $request): void
    {
        self::assertRefused(400, -32602, 1, $request->answerFrom(new SiteMcpFixtureAgent()));
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest, string}> Request and the header that disagrees with its body */
    public static function requestsWithADisagreeingHeader(): iterable
    {
        yield 'version left from an earlier client' => [
            self::discover()->withHeader(McpHttpHeader::PROTOCOL_VERSION, self::EARLIER_VERSION),
            'MCP-Protocol-Version',
        ];
        yield 'another method' => [self::discover()->withHeader(McpHttpHeader::METHOD, 'tools/list'), 'Mcp-Method'];
        yield 'method in another case' => [self::discover()->withHeader(McpHttpHeader::METHOD, 'Server/Discover'), 'Mcp-Method'];
        yield 'another tool' => [self::callTool('find_product')->withHeader(McpHttpHeader::NAME, 'find_order'), 'Mcp-Name'];
        yield 'tool in another case' => [self::callTool('find_product')->withHeader(McpHttpHeader::NAME, 'Find_Product'), 'Mcp-Name'];
        yield 'another tool in the Base64 form' => [
            self::callTool('find_product')->withHeader(McpHttpHeader::NAME, '=?base64?' . base64_encode('find_order') . '?='),
            'Mcp-Name',
        ];
        yield 'plain text in the Base64 form' => [
            self::callTool('find_product')->withHeader(McpHttpHeader::NAME, '=?base64?find_product?='),
            'Mcp-Name',
        ];
    }

    #[DataProvider('requestsWithADisagreeingHeader')]
    public function testRefusesAHeaderThatDisagreesWithTheBody(SiteMcpFixtureRequest $request, string $header): void
    {
        $error = self::assertRefused(400, -32020, 1, $request->answerFrom(new SiteMcpFixtureAgent()));

        self::assertStringStartsWith("The {$header} header does not match ", $error['message']);
    }

    public function testListsTheSupportedVersionsToAnEarlierClient(): void
    {
        $error = self::assertRefused(400, -32022, 'call-1', SiteMcpFixtureRequest::modern(
            McpRpcMethod::SERVER_DISCOVER,
            id: 'call-1',
            version: self::EARLIER_VERSION,
        )->answerFrom(new SiteMcpFixtureAgent()), ['supported' => ['2026-07-28'], 'requested' => '2025-11-25']);

        self::assertStringNotContainsString(self::EARLIER_VERSION, $error['message']);
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest, int}> Request with two mistakes and the code of the first check it fails */
    public static function requestsWithTwoMistakes(): iterable
    {
        yield 'no id and no headers' => [
            self::discover()->withoutHeader(McpHttpHeader::METHOD)->withBody('{"jsonrpc":"2.0","method":"server/discover"}'),
            -32600,
        ];
        yield 'missing header and no _meta' => [self::discover()->withoutHeader(McpHttpHeader::METHOD)->withParams(new stdClass()), -32020];
        yield 'no client capabilities and a disagreeing method' => [
            self::discover()
                ->withHeader(McpHttpHeader::METHOD, 'tools/list')
                ->withParams(['_meta' => [McpMetaKey::PROTOCOL_VERSION => McpProtocolVersion::REVISION_2026_07_28]]),
            -32602,
        ];
        yield 'unsupported version in the body alone' => [
            self::discover()->withParams(['_meta' => SiteMcpFixtureRequest::meta(self::EARLIER_VERSION)]),
            -32020,
        ];
        yield 'unsupported version and an unknown method' => [
            SiteMcpFixtureRequest::modern('tools/list', version: self::EARLIER_VERSION),
            -32022,
        ];
    }

    #[DataProvider('requestsWithTwoMistakes')]
    public function testTheFirstFailedCheckIsTheAnswer(SiteMcpFixtureRequest $request, int $code): void
    {
        $reply = $request->answerFrom(new SiteMcpFixtureAgent());

        self::assertSame(400, $reply->status);
        self::assertSame($code, json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR)['error']['code']);
    }

    /** @return iterable<string, array{SiteMcpFixtureRequest}> Correct requests for methods the server does not have */
    public static function requestsForAnUnknownMethod(): iterable
    {
        yield 'tools/list' => [SiteMcpFixtureRequest::modern('tools/list')];
        yield 'tools/call' => [self::callTool('find_product')];
        yield 'tools/call with the name in the Base64 form' => [
            self::callTool('найти_товар')->withHeader(McpHttpHeader::NAME, '=?base64?' . base64_encode('найти_товар') . '?='),
        ];
    }

    #[DataProvider('requestsForAnUnknownMethod')]
    public function testACorrectRequestNeedsNoDiscoveryBeforeItsMethodIsLookedUp(SiteMcpFixtureRequest $request): void
    {
        self::assertRefused(404, -32601, 1, $request->answerFrom(new SiteMcpFixtureAgent()));
    }

    public function testClientInfoChangesNothing(): void
    {
        $agent = new SiteMcpFixtureAgent();
        $introduced = self::discover()->withParams([
            '_meta' => SiteMcpFixtureRequest::meta() + [McpMetaKey::CLIENT_INFO => ['name' => 'Example', 'version' => '1.0']],
        ])->answerFrom($agent);

        self::assertSame(200, $introduced->status);
        self::assertSame(self::discover()->answerFrom($agent)->body, $introduced->body);
    }

    public function testEveryRequestIsJudgedOnItsOwn(): void
    {
        $agent = new SiteMcpFixtureAgent();
        $first = self::discover()->answerFrom($agent);
        self::assertSame(200, $first->status);

        self::assertRefused(
            400,
            -32022,
            1,
            SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER, version: self::EARLIER_VERSION)->answerFrom($agent),
            ['supported' => ['2026-07-28'], 'requested' => '2025-11-25'],
        );

        self::assertEquals($first, self::discover()->answerFrom($agent));
    }

    /** @return SiteMcpFixtureRequest Correct server/discover request */
    private static function discover(): SiteMcpFixtureRequest
    {
        return SiteMcpFixtureRequest::modern(McpRpcMethod::SERVER_DISCOVER);
    }

    /**
     * @param string $tool Tool to name in the body and in the header
     * @return SiteMcpFixtureRequest Correct tools/call request
     */
    private static function callTool(string $tool): SiteMcpFixtureRequest
    {
        return SiteMcpFixtureRequest::modern(McpRpcMethod::TOOLS_CALL, ['name' => $tool]);
    }

    /**
     * @param int $status Expected HTTP status
     * @param int $code Expected JSON-RPC error code
     * @param string|int|null $id Expected request id, or null when the answer must have no id member
     * @param HttpReplyDTO $reply Reply to check
     * @param array<string, mixed>|null $data Expected error data, or null when there must be none
     * @return array<string, mixed> The error object
     */
    private static function assertRefused(int $status, int $code, string|int|null $id, HttpReplyDTO $reply, ?array $data = null): array
    {
        self::assertSame($status, $reply->status);
        self::assertSame(['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], $reply->headers);

        $answer = json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR);
        $error = $answer['error'];
        self::assertSame(['jsonrpc' => '2.0'] + ($id === null ? [] : ['id' => $id]) + ['error' => $error], $answer);
        self::assertNotSame('', $error['message']);
        self::assertSame(
            ['code' => $code, 'message' => $error['message']] + ($data === null ? [] : ['data' => $data]),
            $error,
        );

        return $error;
    }
}
