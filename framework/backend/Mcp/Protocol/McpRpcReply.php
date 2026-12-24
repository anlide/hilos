<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Constants\HttpConstants;
use Hilos\Core\Exception\LogicException;
use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use stdClass;

/** Builds the HTTP answer to one JSON-RPC message: a single JSON object or an empty body that no cache may keep. */
final class McpRpcReply
{
    /**
     * @param HttpRequestDTO $http Request being answered
     * @param string|int $id JSON-RPC id, returned in the type it came in
     * @param array<string, mixed>|stdClass $result Result of the method; an empty one must be an object
     * @return HttpReplyDTO Reply with status 200
     * @throws LogicException When the result cannot be encoded
     */
    public static function success(HttpRequestDTO $http, string|int $id, array|stdClass $result): HttpReplyDTO
    {
        return self::reply($http, HttpConstants::HTTP_OK, ['id' => $id, 'result' => $result]);
    }

    /**
     * Leaves the id out when the refused request has no usable one.
     *
     * @param HttpRequestDTO $http Request being refused
     * @param McpRpcRefusedException $refusal Why it is refused
     * @return HttpReplyDTO Reply with the status of the error
     * @throws LogicException When the error data cannot be encoded
     */
    public static function refusal(HttpRequestDTO $http, McpRpcRefusedException $refusal): HttpReplyDTO
    {
        $error = ['code' => $refusal->error->value, 'message' => $refusal->getMessage()];
        if ($refusal->data !== null) {
            $error['data'] = $refusal->data;
        }

        return self::reply(
            $http,
            $refusal->error->httpStatus(),
            ($refusal->requestId === null ? [] : ['id' => $refusal->requestId]) + ['error' => $error],
        );
    }

    /**
     * @param HttpRequestDTO $http Notification being answered
     * @param McpInitializedNotification $notification How it was judged
     * @return HttpReplyDTO Reply with an empty body and no content type
     */
    public static function notification(HttpRequestDTO $http, McpInitializedNotification $notification): HttpReplyDTO
    {
        return HttpReplyDTO::response(
            $http,
            $notification->httpStatus(),
            [HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE],
            '',
        );
    }

    /**
     * @param HttpRequestDTO $http Request being answered
     * @param int $status HTTP status
     * @param array<string, mixed> $members Members of the answer besides the JSON-RPC version
     * @return HttpReplyDTO Reply addressed to the request's connection
     * @throws LogicException When the members cannot be encoded
     */
    private static function reply(HttpRequestDTO $http, int $status, array $members): HttpReplyDTO
    {
        $body = json_encode(
            ['jsonrpc' => McpRpcRequest::JSON_RPC_VERSION] + $members,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if ($body === false) {
            throw new LogicException('A JSON-RPC answer could not be encoded: ' . json_last_error_msg() . '.');
        }

        return HttpReplyDTO::response($http, $status, [
            HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON,
            HttpConstants::HEADER_CACHE_CONTROL => HttpConstants::CACHE_CONTROL_NO_STORE,
        ], $body);
    }
}
