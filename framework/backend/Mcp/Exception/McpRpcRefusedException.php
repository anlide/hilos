<?php

declare(strict_types=1);

namespace Hilos\Mcp\Exception;

use Hilos\Mcp\Protocol\McpRpcError;

/** A JSON-RPC request refused by the protocol checks, with everything its error answer carries. */
final class McpRpcRefusedException extends McpException
{
    /**
     * @param McpRpcError $error Code of the refusal
     * @param string $message Text sent to the client; repeats nothing the client sent
     * @param string|int|null $requestId Id of the refused request, or null when the request has no usable one
     * @param array<string, mixed>|null $data Details of the error, or null for an error without them
     */
    public function __construct(
        public readonly McpRpcError $error,
        string $message,
        public readonly string|int|null $requestId = null,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }
}
