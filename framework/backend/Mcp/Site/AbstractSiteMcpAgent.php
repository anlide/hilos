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
use Hilos\Mcp\Protocol\McpInitializedNotification;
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
 * Every message is judged on its own: the server keeps nothing between two of them, so it neither
 * remembers a negotiated version nor checks that initialize came first. It answers server/discover
 * of the 2026-07-28 revision and initialize, notifications/initialized and ping of the 2025-11-25
 * one, and refuses every other method as unknown.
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
     * Answers one JSON-RPC message with exactly one reply, a refusal included.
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
            $reply = $request instanceof McpInitializedNotification
                ? McpRpcReply::notification($data, $request)
                : McpRpcReply::success($data, $request->id, self::result($request));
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
     * Each method here belongs to one revision; in the other one it is unknown.
     *
     * @param McpRpcRequest $request Request that passed the protocol checks
     * @return array<string, mixed>|stdClass Result of its method
     * @throws McpRpcRefusedException When its revision has no such method on this server
     * @throws LogicException When the framework's own version is unknown
     */
    private static function result(McpRpcRequest $request): array|stdClass
    {
        return match ([$request->protocolVersion, $request->method]) {
            [McpProtocolVersion::REVISION_2026_07_28, McpRpcMethod::SERVER_DISCOVER] => self::discovery(),
            [McpProtocolVersion::REVISION_2025_11_25, McpRpcMethod::INITIALIZE] => self::initialization(),
            [McpProtocolVersion::REVISION_2025_11_25, McpRpcMethod::PING] => new stdClass(),
            default => throw new McpRpcRefusedException(
                McpRpcError::METHOD_NOT_FOUND,
                'The server does not support this method.',
                $request->id,
            ),
        };
    }

    /**
     * @return array<string, mixed> Result of server/discover
     * @throws LogicException When the framework's own version is unknown
     */
    private static function discovery(): array
    {
        return [
            'resultType' => 'complete',
            'supportedVersions' => McpProtocolVersion::supported(),
            'capabilities' => self::capabilities(),
            'ttlMs' => self::DISCOVER_TTL_MS,
            'cacheScope' => 'public',
            '_meta' => [McpMetaKey::SERVER_INFO => McpServerInfo::describe()],
        ];
    }

    /**
     * Selects the same version whatever the client proposed; a client that cannot use it leaves.
     *
     * @return array<string, mixed> Result of initialize
     * @throws LogicException When the framework's own version is unknown
     */
    private static function initialization(): array
    {
        return [
            'protocolVersion' => McpProtocolVersion::REVISION_2025_11_25,
            'capabilities' => self::capabilities(),
            'serverInfo' => McpServerInfo::describe(),
        ];
    }

    /** @return stdClass What the server implements beyond the protocol itself, the same in both revisions: nothing yet */
    private static function capabilities(): stdClass
    {
        return new stdClass();
    }
}
