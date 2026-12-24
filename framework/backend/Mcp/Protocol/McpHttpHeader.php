<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

/** Request headers that repeat fields of the JSON-RPC body. */
final class McpHttpHeader
{
    public const string PROTOCOL_VERSION = 'MCP-Protocol-Version';

    public const string METHOD = 'Mcp-Method';

    public const string NAME = 'Mcp-Name';

    /** Encoded form of a name that a header cannot carry as plain text. */
    private const string BASE64_FORM = '/\A=\?base64\?(.*)\?=\z/s';

    /**
     * Compares byte for byte, decoding the Base64 form first. A value that does not decode carries no name.
     *
     * @param string $value Received Mcp-Name value
     * @param string $name Name from the request body
     * @return bool Whether the header carries that name
     */
    public static function carriesName(string $value, string $name): bool
    {
        if (preg_match(self::BASE64_FORM, $value, $matches) === 1) {
            return base64_decode($matches[1], true) === $name;
        }

        return $value === $name;
    }
}
