<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Constants\HttpConstants;

/** JSON-RPC and MCP error codes of a refused request. */
enum McpRpcError: int
{
    case PARSE_ERROR = -32700;
    case INVALID_REQUEST = -32600;
    case METHOD_NOT_FOUND = -32601;
    case INVALID_PARAMS = -32602;
    case INTERNAL_ERROR = -32603;
    case HEADER_MISMATCH = -32020;
    case UNSUPPORTED_PROTOCOL_VERSION = -32022;

    /** @return int Status of the HTTP response that carries the error */
    public function httpStatus(): int
    {
        return match ($this) {
            self::METHOD_NOT_FOUND => HttpConstants::HTTP_NOT_FOUND,
            self::INTERNAL_ERROR => HttpConstants::HTTP_INTERNAL_ERROR,
            default => HttpConstants::HTTP_BAD_REQUEST,
        };
    }
}
