<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

/** JSON-RPC methods the protocol checks know by name. */
final class McpRpcMethod
{
    public const string SERVER_DISCOVER = 'server/discover';

    /** Opens the 2025-11-25 exchange. */
    public const string INITIALIZE = 'initialize';

    /** Tells that the client is ready after initialize. A notification: it has no id and no JSON answer. */
    public const string INITIALIZED = 'notifications/initialized';

    public const string PING = 'ping';

    public const string TOOLS_LIST = 'tools/list';

    /** The method whose request also names its tool in the Mcp-Name header. */
    public const string TOOLS_CALL = 'tools/call';
}
