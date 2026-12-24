<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

/** Keys the protocol reserves in the _meta object of a request and of a result. */
final class McpMetaKey
{
    public const string PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';

    public const string CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';

    /** Self-reported and optional; no answer depends on it. */
    public const string CLIENT_INFO = 'io.modelcontextprotocol/clientInfo';

    public const string SERVER_INFO = 'io.modelcontextprotocol/serverInfo';
}
