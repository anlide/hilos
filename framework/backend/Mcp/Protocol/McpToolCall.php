<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Mcp\Exception\McpRpcRefusedException;
use stdClass;

/** The outer parameters of tools/call, before tool lookup and admission. */
final readonly class McpToolCall
{
    /**
     * @param string $name Exact external tool name
     * @param stdClass $arguments Arguments with the original JSON types of their values
     */
    private function __construct(public string $name, public stdClass $arguments)
    {
    }

    /**
     * @param stdClass $params Parsed tools/call parameters
     * @param string|int $id JSON-RPC id in the type the client sent it
     * @return self The requested tool and its arguments, empty when arguments were omitted
     * @throws McpRpcRefusedException When name or arguments has the wrong form
     */
    public static function fromParams(stdClass $params, string|int $id): self
    {
        $name = $params->name ?? null;
        if (!is_string($name)) {
            throw new McpRpcRefusedException(McpRpcError::INVALID_PARAMS, 'params.name must be a string.', $id);
        }

        $arguments = property_exists($params, 'arguments') ? $params->arguments : new stdClass();
        if (!$arguments instanceof stdClass) {
            throw new McpRpcRefusedException(McpRpcError::INVALID_PARAMS, 'params.arguments must be an object.', $id);
        }

        return new self($name, $arguments);
    }
}
