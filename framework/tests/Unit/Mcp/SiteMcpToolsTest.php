<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpAdmittedCall;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\McpParameterType;
use Hilos\Mcp\McpServiceOperations;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpRpcReply;
use Hilos\Mcp\Protocol\McpRpcRequest;
use Hilos\Mcp\Protocol\McpToolCall;
use Hilos\Mcp\Protocol\McpToolList;
use Hilos\Mcp\Protocol\McpToolReply;
use Hilos\Mcp\Site\McpToolCatalog;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureRequest;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** Request and reply forms exercised at their PHP entries. */
final class SiteMcpToolsTest extends TestCase
{
    private const string CORRELATION_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OPERATION = 'stock_count';

    /** @return iterable<string, array{string, string|int}> Revision and request ID */
    public static function revisions(): iterable
    {
        yield 'self-contained' => [McpProtocolVersion::REVISION_2026_07_28, 0];
        yield 'negotiated' => [McpProtocolVersion::REVISION_2025_11_25, '0'];
    }

    #[DataProvider('revisions')]
    public function testTheWholeListHasTheRequestedRevisionAndRefusesAnyCursor(string $version, string|int $id): void
    {
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation(self::OPERATION, McpAddress::SITE, McpAccess::GUEST),
        ]);
        $http = self::request($version, $id, McpRpcMethod::TOOLS_LIST);
        $list = McpToolList::fromRpc(self::rpc($http));
        $reply = $list->reply($http, McpToolCatalog::listTools($catalog, McpCaller::guest(McpAddress::SITE)));
        self::assertSame(HttpConstants::HTTP_OK, $reply->status);
        self::assertSame(self::jsonHeaders(), $reply->headers);
        self::assertSame(self::CORRELATION_ID, $reply->correlationId);
        self::assertSame($http->originNodeId, $reply->originNodeId);
        $expected = '{"tools":[{"name":"stock_count","title":"Operation","description":"Operation of a test catalog.",'
            . '"inputSchema":{"type":"object","properties":{},"required":[],"additionalProperties":false}}]';
        if ($version === McpProtocolVersion::REVISION_2026_07_28) {
            $expected .= ',"resultType":"complete","ttlMs":0,"cacheScope":"private"';
        }
        self::assertSame('{"jsonrpc":"2.0","id":' . json_encode($id) . ',"result":' . $expected . '}}', $reply->body);

        foreach (['next', '', null] as $cursor) {
            $http = self::request($version, $id, McpRpcMethod::TOOLS_LIST, ['cursor' => $cursor]);
            try {
                McpToolList::fromRpc(self::rpc($http));
                self::fail('A supplied cursor must be refused.');
            } catch (McpRpcRefusedException $refusal) {
                $reply = McpRpcReply::refusal($http, $refusal);
                self::assertSame(HttpConstants::HTTP_BAD_REQUEST, $reply->status);
                self::assertSame(self::jsonHeaders(), $reply->headers);
                self::assertSame(
                    ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'tools/list does not accept a cursor.']],
                    json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR),
                );
            }
        }
    }

    #[DataProvider('revisions')]
    public function testOnlyAnAbsentArgumentsFieldOrAnObjectCanEnterAdmission(string $version, string|int $id): void
    {
        foreach ([[], ['arguments' => new stdClass()]] as $optional) {
            $rpc = self::rpc(self::request($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => self::OPERATION] + $optional));
            $tool = McpToolCall::fromParams($rpc->params, $rpc->id);
            self::assertSame(self::OPERATION, $tool->name);
            self::assertSame('{}', json_encode($tool->arguments, JSON_THROW_ON_ERROR));
        }
        foreach ([null, [], ['label'], 'label'] as $invalid) {
            $http = self::request($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => self::OPERATION, 'arguments' => $invalid]);
            $rpc = self::rpc($http);
            try {
                McpToolCall::fromParams($rpc->params, $rpc->id);
                self::fail('The argument field is present and is not an object.');
            } catch (McpRpcRefusedException $refusal) {
                $reply = McpRpcReply::refusal($http, $refusal);
                self::assertSame(HttpConstants::HTTP_BAD_REQUEST, $reply->status);
                self::assertSame(self::jsonHeaders(), $reply->headers);
                self::assertSame(
                    ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => 'params.arguments must be an object.']],
                    json_decode($reply->body, true, flags: JSON_THROW_ON_ERROR),
                );
            }
        }

        $this->expectException(McpRpcRefusedException::class);
        $this->expectExceptionMessage('params.name must be a string.');
        McpToolCall::fromParams((object)['name' => 17], $id);
    }

    #[DataProvider('revisions')]
    public function testAdmissionChecksTheOriginalTypesAndOnlyThenNormalizesTheArguments(string $version, string|int $id): void
    {
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation(self::OPERATION, McpAddress::SITE, McpAccess::GUEST, parameters: [
                McpTestOperations::parameter('minimum', McpParameterType::INTEGER),
                McpTestOperations::parameter('weight', McpParameterType::NUMBER),
                McpTestOperations::parameter('options', McpParameterType::OBJECT),
                McpTestOperations::parameter('7', McpParameterType::STRING),
            ]),
        ], McpServiceOperations::declarations());
        $caller = McpCaller::guest(McpAddress::SITE);
        $valid = (object)['minimum' => 2, 'weight' => 2.0, 'options' => (object)['box' => [(object)['tag' => false]]], '7' => 'bin'];
        $direct = self::rpc(self::request($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => self::OPERATION, 'arguments' => $valid]));
        $tool = McpToolCall::fromParams($direct->params, $direct->id);
        self::assertSame(
            ['minimum' => 2, 'weight' => 2.0, 'options' => ['box' => [['tag' => false]]], 7 => 'bin'],
            McpAdmittedCall::direct($catalog, $caller, $tool->name, $tool->arguments)->arguments,
        );

        $invalid = (object)['options' => [], 'minimum' => 2.0, 'weight' => null, 'extra' => 'confidential', 'alsoExtra' => 5];
        $runner = self::rpc(self::request($version, $id, McpRpcMethod::TOOLS_CALL, [
            'name' => McpServiceOperations::RUN_READ,
            'arguments' => (object)['operation' => self::OPERATION, 'params' => $invalid],
        ]));
        $tool = McpToolCall::fromParams($runner->params, $runner->id);
        $admittedRunner = McpAdmittedCall::direct($catalog, $caller, $tool->name, $tool->arguments);
        try {
            McpAdmittedCall::run(
                $catalog,
                $caller,
                $admittedRunner->operation->level,
                $admittedRunner->arguments['operation'],
                $tool->arguments->params,
            );
            self::fail('The target arguments do not fit their declarations.');
        } catch (McpCallRefusedException $refusal) {
            self::assertSame(McpOutcome::INVALID_PARAMETERS, $refusal->outcome);
            self::assertToolResult(
                McpToolReply::forRequest($runner)->formatAdmissionRefusal($id, $refusal),
                $version,
                $id,
                '{"outcome":"invalid_parameters","errors":["Parameter \"minimum\" must be of type integer.",'
                    . '"Parameter \"weight\" must be of type number.","Parameter \"options\" must be of type object.",'
                    . '"Parameter \"7\" is required.","Parameter \"extra\" is not declared.","Parameter \"alsoExtra\" is not declared."]}',
                true,
            );
        }
        $valid->options = new stdClass();
        $admitted = McpAdmittedCall::run($catalog, $caller, McpLevel::READ, self::OPERATION, $valid);
        self::assertSame([], $admitted->arguments['options']);
    }

    #[DataProvider('revisions')]
    public function testOuterAndDeclaredObjectsAreCheckedAtTheirOwnBoundary(string $version, string|int $id): void
    {
        $catalog = McpTestOperations::catalog([
            McpTestOperations::operation(self::OPERATION, McpAddress::SITE, McpAccess::GUEST, parameters: [
                McpTestOperations::parameter('options', McpParameterType::OBJECT),
            ]),
        ], McpServiceOperations::declarations());
        $caller = McpCaller::guest(McpAddress::SITE);
        $cases = [
            [self::OPERATION, (object)['0' => 'first'], 'Arguments must be an object with named values, not a list.'],
            [self::OPERATION, (object)['options' => (object)['0' => 'first']], 'Parameter "options" must be of type object.'],
            [
                McpServiceOperations::RUN_READ,
                (object)['operation' => self::OPERATION, 'params' => []],
                'Parameter "params" must be of type object.',
            ],
            [
                McpServiceOperations::RUN_READ,
                (object)['operation' => self::OPERATION, 'params' => null],
                'Parameter "params" must be of type object.',
            ],
        ];
        foreach ($cases as [$name, $arguments, $error]) {
            $rpc = self::rpc(self::request($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => $name, 'arguments' => $arguments]));
            $tool = McpToolCall::fromParams($rpc->params, $rpc->id);
            try {
                McpAdmittedCall::direct($catalog, $caller, $tool->name, $tool->arguments);
                self::fail('The tool argument object does not fit its declaration.');
            } catch (McpCallRefusedException $refusal) {
                self::assertSame(McpOutcome::INVALID_PARAMETERS, $refusal->outcome);
                self::assertSame([$error], $refusal->errors);
            }
        }
    }

    #[DataProvider('revisions')]
    public function testEveryJsonValueHasTheSameShapeInBothRepresentations(string $version, string|int $id): void
    {
        $rpc = self::rpc(self::request($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => self::OPERATION]));
        $formatter = McpToolReply::forRequest($rpc);
        foreach (['{}', '[]', '{"empty":{},"list":[[],{},2.0]}', '[0,false,null]', '0', 'false', 'true', '2.0', '"value"', 'null'] as $json) {
            $reply = McpOperationReplySignalData::ok(self::CORRELATION_ID, self::OPERATION, $json);
            self::assertToolResult($formatter->format($rpc->id, $reply), $version, $id, '{"value":' . $json . '}', false);
        }
    }

    public function testTheSearchAndOperationRepliesKeepTheirRevisionWhenAnsweredInReverseOrder(): void
    {
        $old = McpProtocolVersion::REVISION_2025_11_25;
        $new = McpProtocolVersion::REVISION_2026_07_28;
        $first = self::rpc(self::request($old, '0', McpRpcMethod::TOOLS_CALL, ['name' => McpServiceOperations::FIND_OPERATION]));
        $second = self::rpc(self::request($new, 0, McpRpcMethod::TOOLS_CALL, ['name' => self::OPERATION]));
        $search = McpToolReply::forRequest($first, isSearch: true);
        $operation = McpToolReply::forRequest($second);
        $result = McpOperationReplySignalData::ok(self::CORRELATION_ID, self::OPERATION, '2.0');
        self::assertToolResult($operation->format($second->id, $result), $new, 0, '{"value":2.0}', false);
        $result = McpOperationReplySignalData::ok(self::CORRELATION_ID, McpServiceOperations::FIND_OPERATION, '{"operations":[]}');
        self::assertToolResult($search->format($first->id, $result), $old, '0', '{"operations":[]}', false);

        $this->expectException(LogicException::class);
        $search->format($first->id, McpOperationReplySignalData::ok(self::CORRELATION_ID, McpServiceOperations::FIND_OPERATION, '[]'));
    }

    #[DataProvider('revisions')]
    public function testRefusalsUseSafeExplanationsAndTechnicalErrorsCarryOnlyTheirOwnStatus(string $version, string|int $id): void
    {
        $rpc = self::rpc(self::request($version, $id, McpRpcMethod::TOOLS_CALL, ['name' => self::OPERATION]));
        $formatter = McpToolReply::forRequest($rpc);
        $refusals = [
            [McpOutcome::SIGN_IN_REQUIRED, '{"outcome":"sign_in_required","errors":["Sign in to call this operation."]}'],
            [McpOutcome::FORBIDDEN, '{"outcome":"forbidden","errors":["You do not have access to this operation."]}'],
            [McpOutcome::WRONG_LEVEL, '{"outcome":"wrong_level","errors":["The operation cannot be called this way."]}'],
            [McpOutcome::INVALID_PARAMETERS, '{"outcome":"invalid_parameters","errors":["The arguments do not match the operation parameters."]}'],
            [McpOutcome::NOT_FOUND, '{"outcome":"not_found","errors":["The requested operation or object was not found."]}'],
        ];
        foreach ($refusals as [$outcome, $expected]) {
            $refusal = new McpCallRefusedException($outcome, ['Object 17 could not be used.']);
            $reply = McpOperationReplySignalData::refused(self::CORRELATION_ID, self::OPERATION, $refusal);
            self::assertToolResult($formatter->format($rpc->id, $reply), $version, $id, $expected, true);
            if ($outcome !== McpOutcome::INVALID_PARAMETERS) {
                self::assertToolResult($formatter->formatAdmissionRefusal($rpc->id, $refusal), $version, $id, $expected, true);
            }
        }

        $notDelivered = McpOperationReplySignalData::notDelivered(self::CORRELATION_ID, self::OPERATION);
        $unknown = McpOperationReplySignalData::unknown(self::CORRELATION_ID, self::OPERATION);
        self::assertInternalError($formatter->format($rpc->id, $notDelivered), $id, [
            'message' => 'The operation did not start.', 'data' => ['status' => 'not_delivered'],
        ]);
        $unknownError = [
            'message' => 'The operation outcome is unknown. Repeating the call may repeat its effects.',
            'data' => ['status' => 'unknown'],
        ];
        self::assertInternalError($formatter->format($rpc->id, $unknown), $id, $unknownError);

        try {
            $formatter->format($rpc->id, McpOperationReplySignalData::ok(self::CORRELATION_ID, self::OPERATION, '{'));
            self::fail('The stored result could not be read.');
        } catch (JsonException) {
            self::assertInternalError(McpToolReply::unknown($rpc->id), $id, $unknownError);
        }

        $http = self::request($version, $id, McpRpcMethod::TOOLS_LIST);
        $listFailure = McpToolList::fromRpc(self::rpc($http))->internalError($http);
        self::assertInternalError(
            ['status' => $listFailure->status, 'headers' => $listFailure->headers, 'body' => $listFailure->body],
            $id,
            ['message' => 'The tool list could not be built.'],
        );
    }

    /** @param array<string, mixed>|null $params Parameters besides modern metadata */
    private static function request(string $version, string|int $id, string $method, ?array $params = null): HttpRequestDTO
    {
        $fixture = $version === McpProtocolVersion::REVISION_2026_07_28
            ? SiteMcpFixtureRequest::modern($method, $params ?? [], $id)
            : SiteMcpFixtureRequest::negotiated($method, $params, $id);

        return $fixture->parked(self::CORRELATION_ID, 'node-2');
    }

    private static function rpc(HttpRequestDTO $http): McpRpcRequest
    {
        $rpc = McpRpcRequest::fromHttp($http);
        self::assertInstanceOf(McpRpcRequest::class, $rpc);

        return $rpc;
    }

    /** @return array<string, string> Headers of a JSON-RPC response */
    private static function jsonHeaders(): array
    {
        return [
            HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
            HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE,
        ];
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $reply Formatted tool result */
    private static function assertToolResult(array $reply, string $version, string|int $id, string $contentJson, bool $isError): void
    {
        self::assertSame(HttpConstants::HTTP_OK, $reply['status']);
        self::assertSame(self::jsonHeaders(), $reply['headers']);
        $rpc = json_decode($reply['body'], flags: JSON_THROW_ON_ERROR);
        self::assertSame(['jsonrpc', 'id', 'result'], array_keys((array)$rpc));
        self::assertSame('2.0', $rpc->jsonrpc);
        self::assertSame($id, $rpc->id);
        $keys = ['content', 'structuredContent', 'isError'];
        if ($version === McpProtocolVersion::REVISION_2026_07_28) {
            $keys[] = 'resultType';
            self::assertSame('complete', $rpc->result->resultType);
        }
        self::assertSame($keys, array_keys((array)$rpc->result));
        self::assertSame($isError, $rpc->result->isError);
        self::assertSame(
            [['type' => 'text', 'text' => $contentJson]],
            array_map(static fn (stdClass $item): array => (array)$item, $rpc->result->content),
        );
        self::assertSame($contentJson, json_encode($rpc->result->structuredContent, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $reply Formatted RPC error
     * @param array<string, mixed> $error Expected error fields besides the code
     */
    private static function assertInternalError(array $reply, string|int $id, array $error): void
    {
        self::assertSame(HttpConstants::HTTP_INTERNAL_ERROR, $reply['status']);
        self::assertSame(self::jsonHeaders(), $reply['headers']);
        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603] + $error],
            json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR),
        );
    }
}
