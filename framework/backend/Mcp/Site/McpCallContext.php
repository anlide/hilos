<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpRpcRequest;

/**
 * What the Site MCP server knows about one call besides the call itself: when it came, from which client, in which visit.
 *
 * Built anew for every request, so nothing a client said about itself in an earlier one is known here.
 */
final readonly class McpCallContext
{
    private const int CLIENT_NAME_MAX_CHARS = 255;

    /**
     * @param int $receivedAtMs Moment the server received the call, by its own monotonic clock
     * @param ?string $clientName Name the client gave itself in this request, or null
     * @param ?string $visitId Id of the visit set by the server, or null
     */
    private function __construct(public int $receivedAtMs, public ?string $clientName, public ?string $visitId)
    {
    }

    /**
     * Takes the client's name from params._meta of the request alone and leaves an unusable one out.
     *
     * @param McpRpcRequest $request Recognized call
     * @param int $receivedAtMs Moment the server received it, by its own monotonic clock
     * @param ?string $visitId Id of the visit set by the server, never read from the request, or null
     * @return self Context of this call
     */
    public static function fromRequest(McpRpcRequest $request, int $receivedAtMs, ?string $visitId = null): self
    {
        return new self(
            $receivedAtMs,
            self::readClientName($request->params->_meta->{McpMetaKey::CLIENT_INFO}->name ?? null),
            $visitId,
        );
    }

    /**
     * @param mixed $name Decoded JSON value
     * @return ?string The name as sent, or null when it is no name: not a text, blank, too long, with control characters or a URL
     */
    private static function readClientName(mixed $name): ?string
    {
        if (!is_string($name)
            || mb_trim($name) === ''
            || mb_strlen($name) > self::CLIENT_NAME_MAX_CHARS
            || preg_match('/\p{Cc}/u', $name) !== 0
            || str_contains($name, '://')
        ) {
            return null;
        }

        return $name;
    }
}
