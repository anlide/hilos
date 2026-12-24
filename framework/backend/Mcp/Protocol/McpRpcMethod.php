<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

/** JSON-RPC methods the protocol checks know by name. */
final class McpRpcMethod
{
    public const string SERVER_DISCOVER = 'server/discover';

    /** The method whose request also names its tool in the Mcp-Name header. */
    public const string TOOLS_CALL = 'tools/call';
}
