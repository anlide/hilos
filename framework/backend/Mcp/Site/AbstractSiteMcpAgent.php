<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HttpConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\LogicException;
use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Mcp\Protocol\McpHttpHeader;
use Hilos\Mcp\Protocol\McpMetaKey;
use Hilos\Mcp\Protocol\McpProtocolVersion;
use Hilos\Mcp\Protocol\McpRpcError;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpRpcReply;
use Hilos\Mcp\Protocol\McpRpcRequest;
use Hilos\Mcp\Protocol\McpServerInfo;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use stdClass;

/**
 * The Site MCP server: answers POST {@see SiteMcpHttp::PATH}.
 *
 * Every request is judged on its own: the server keeps nothing between two of them, so a client
 * may start with any method. It answers server/discover and refuses every other method as unknown.
 *
 * A project turns the server on by registering a concrete subclass, together with an
 * {@see AbstractSiteMcpAgentDaemon}, under {@see HilosAgentType::HILOS_SITE_MCP}.
 */
abstract class AbstractSiteMcpAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_SITE_MCP;

    /** The MCP address with the headers the protocol checks against the body. */
    public const array AGENT_HTTP_ROUTES = [
        HttpConstants::METHOD_POST => [
            SiteMcpHttp::PATH => [McpHttpHeader::PROTOCOL_VERSION, McpHttpHeader::METHOD, McpHttpHeader::NAME],
        ],
    ];

    public const array MCP_HTTP_ROUTES = [
        HttpConstants::METHOD_POST => [SiteMcpHttp::PATH],
    ];

    /** How long a client may keep the discovery answer: one hour. */
    private const int DISCOVER_TTL_MS = 3_600_000;

    /**
     * Answers one JSON-RPC request with exactly one reply, a refusal included.
     *
     * Nothing the client sent is written to the journal.
     *
     * @param HttpRequestDTO $data Parked POST with the raw body and the selected headers
     * @param string $source Signal source
     * @param string $name Signal name, the method and the path
     * @throws InvalidArgumentException When the reply cannot be named after the request
     * @throws LogicException When the framework's own version is unknown or the answer cannot be encoded
     */
    public function onSignalHttpRequest(HttpRequestDTO $data, string $source, string $name): void
    {
        try {
            $request = McpRpcRequest::fromHttp($data);
            $reply = match ($request->method) {
                McpRpcMethod::SERVER_DISCOVER => McpRpcReply::success($data, $request->id, self::discovery()),
                default => throw new McpRpcRefusedException(
                    McpRpcError::METHOD_NOT_FOUND,
                    'The server does not support this method.',
                    $request->id,
                ),
            };
        } catch (McpRpcRefusedException $refusal) {
            $reply = McpRpcReply::refusal($data, $refusal);
        }

        $this->replyToHttpRequest($reply);
    }

    /** The server holds nothing to release. */
    public function onStop(): void
    {
    }

    /**
     * Names only what the server implements, so the capabilities are an empty object.
     *
     * @return array<string, mixed> Result of server/discover
     * @throws LogicException When the framework's own version is unknown
     */
    private static function discovery(): array
    {
        return [
            'resultType' => 'complete',
            'supportedVersions' => McpProtocolVersion::supported(),
            'capabilities' => new stdClass(),
            'ttlMs' => self::DISCOVER_TTL_MS,
            'cacheScope' => 'public',
            '_meta' => [McpMetaKey::SERVER_INFO => McpServerInfo::describe()],
        ];
    }
}
