<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Constants\HttpConstants;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\Protocol\McpRpcRequest;
use Hilos\Mcp\Site\McpOperationReplyFormatter;

/** Tells the client everything the server learned about its call, always under HTTP 200. */
final class McpDeliveryFixtureFormatter implements McpOperationReplyFormatter
{
    /**
     * @param string|int $rpcId JSON-RPC id of the request
     * @param McpOperationReplySignalData $reply How the call ended
     * @return array{status: int, headers: array<string, string>, body: string} JSON-RPC result: status, outcome, errors, value
     */
    public function format(string|int $rpcId, McpOperationReplySignalData $reply): array
    {
        $body = [
            'jsonrpc' => McpRpcRequest::JSON_RPC_VERSION,
            'id' => $rpcId,
            'result' => [
                'status' => $reply->status->value,
                'outcome' => $reply->outcome?->value,
                'errors' => $reply->errors,
                'value' => $reply->resultJson === null ? null : json_decode($reply->resultJson, flags: JSON_THROW_ON_ERROR),
            ],
        ];

        return [
            'status' => HttpConstants::HTTP_OK,
            'headers' => [HttpConstants::HEADER_CONTENT_TYPE => HttpConstants::CONTENT_TYPE_JSON],
            'body' => json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ];
    }
}
