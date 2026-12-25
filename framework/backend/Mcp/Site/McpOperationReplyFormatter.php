<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Hilos\HilosException;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use JsonException;

/**
 * Writes the HTTP answer to a client whose operation call has ended.
 *
 * An implementation keeps no state: one instance may wait with several calls at once and write their
 * answers in any order. It never names the connection, because the server addresses the answer itself.
 */
interface McpOperationReplyFormatter
{
    /**
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpOperationReplySignalData $reply How the call ended; the result is still unread text
     * @return array{status: int, headers: array<string, string>, body: string} HTTP answer without its address
     * @throws HilosException When the answer cannot be built
     * @throws JsonException When the result cannot be read or the answer cannot be written as JSON
     */
    public function format(string|int $rpcId, McpOperationReplySignalData $reply): array;
}
