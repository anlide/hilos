<?php

declare(strict_types=1);

namespace Hilos\Mcp\Protocol;

use Hilos\Core\Exception\LogicException;
use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Mcp\Site\McpToolCatalog;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;

/** A request for the entire current tool list, with its own reply revision. */
final readonly class McpToolList
{
    private const int LIST_TTL_MS = 0;

    /**
     * @param string|int $id JSON-RPC id in the type the client sent it
     * @param string $protocolVersion Revision of this list request
     */
    private function __construct(private string|int $id, private string $protocolVersion)
    {
    }

    /**
     * @param McpRpcRequest $request Parsed tools/list request
     * @return self Accepted request for the complete list
     * @throws McpRpcRefusedException When the request supplies a cursor
     */
    public static function fromRpc(McpRpcRequest $request): self
    {
        if (property_exists($request->params, 'cursor')) {
            throw new McpRpcRefusedException(McpRpcError::INVALID_PARAMS, 'tools/list does not accept a cursor.', $request->id);
        }

        return new self($request->id, $request->protocolVersion);
    }

    /**
     * @param HttpRequestDTO $http Request whose list was built
     * @param array{tools: list<array{name: string, title: string, description: string, inputSchema: array<string, mixed>}>} $list
     *     Catalog projection from {@see McpToolCatalog::listTools()}
     * @return HttpReplyDTO The complete list for the request's revision
     * @throws LogicException When the list cannot be encoded
     */
    public function reply(HttpRequestDTO $http, array $list): HttpReplyDTO
    {
        if ($this->protocolVersion === McpProtocolVersion::REVISION_2026_07_28) {
            $list += McpRpcReply::COMPLETE_RESULT + ['ttlMs' => self::LIST_TTL_MS, 'cacheScope' => 'private'];
        }

        return McpRpcReply::success($http, $this->id, $list);
    }

    /**
     * @param HttpRequestDTO $http Request whose list could not be built
     * @return HttpReplyDTO JSON-RPC internal error for the list request
     * @throws LogicException When the error cannot be encoded
     */
    public function internalError(HttpRequestDTO $http): HttpReplyDTO
    {
        return McpRpcReply::refusal(
            $http,
            new McpRpcRefusedException(McpRpcError::INTERNAL_ERROR, 'The tool list could not be built.', $this->id),
        );
    }
}
