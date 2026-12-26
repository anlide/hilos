<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Hilos\Core\Router\SignalSource;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Socket\Http\DTO\HttpRequestDTO;

/**
 * Operation calls that one instance of the Site MCP server waits for.
 *
 * They stay in the memory of that instance and not in Hilos::$rt, because nobody else could use them:
 * the number of a send means something only to the instance that sent it, and the connection to answer
 * is held by the HTTP server, not here. After a restart there is nothing to restore either.
 */
final class McpPendingOperations
{
    /** Longest wait for the end of a call, counted by the server itself and not by the transport */
    private const int WAIT_MS = 30_000;

    /** @var array<string, McpPendingOperation> Waiting calls by correlation id, oldest first */
    private array $calls = [];

    /** @var array<int, string> Correlation ids of the waiting calls by the number of their send */
    private array $correlationIds = [];

    /**
     * Starts the wait of a call that is about to be sent.
     *
     * @param HttpRequestDTO $request Request to answer; no call may wait under its correlation id yet
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param McpOperationDefinition $operation Admitted operation
     * @param McpOperationReplyFormatter $formatter Writer of the client's answer
     * @param McpCallObservation $observation Observation to finish when the call ends
     * @param int $nowMs Present moment of the monotonic clock
     * @return McpPendingOperation Waiting call
     */
    public function register(
        HttpRequestDTO $request,
        string|int $rpcId,
        McpOperationDefinition $operation,
        McpOperationReplyFormatter $formatter,
        McpCallObservation $observation,
        int $nowMs,
    ): McpPendingOperation {
        return $this->calls[$request->correlationId] = new McpPendingOperation(
            $request->correlationId,
            $request->originNodeId,
            $rpcId,
            $operation->name,
            SignalSource::describe(new SignalSource(SignalSource::AGENT, $operation->agentType)),
            $formatter,
            $observation,
            $nowMs + self::WAIT_MS,
        );
    }

    /**
     * @param McpPendingOperation $call Waiting call that has just been sent
     * @param int $sendId Number of that send
     */
    public function bindSend(McpPendingOperation $call, int $sendId): void
    {
        $call->sendId = $sendId;
        $this->correlationIds[$sendId] = $call->correlationId;
    }

    /**
     * @param string $correlationId Id of an HTTP request
     * @return ?McpPendingOperation Call that waits under it, or null when none does
     */
    public function find(string $correlationId): ?McpPendingOperation
    {
        return $this->calls[$correlationId] ?? null;
    }

    /**
     * @param int $sendId Number of a send
     * @return ?McpPendingOperation Waiting call it carries, or null when it carries none
     */
    public function findBySend(int $sendId): ?McpPendingOperation
    {
        $correlationId = $this->correlationIds[$sendId] ?? null;

        return $correlationId === null ? null : $this->find($correlationId);
    }

    /**
     * Every call waits equally long, so the oldest one is the first to run out of time.
     *
     * @param int $nowMs Present moment of the monotonic clock
     * @return ?McpPendingOperation Oldest call when it has waited too long, otherwise null
     */
    public function firstExpired(int $nowMs): ?McpPendingOperation
    {
        $oldest = array_first($this->calls);

        return $oldest !== null && $oldest->expiresAtMs <= $nowMs ? $oldest : null;
    }

    /** @return list<McpCallObservation> Observations of the calls that still wait, oldest first */
    public function observations(): array
    {
        return array_values(array_map(static fn (McpPendingOperation $call): McpCallObservation => $call->observation, $this->calls));
    }

    /** @param McpPendingOperation $call Call that ended; both its id and the number of its send are free again */
    public function release(McpPendingOperation $call): void
    {
        unset($this->calls[$call->correlationId]);
        if ($call->sendId !== null) {
            unset($this->correlationIds[$call->sendId]);
        }
    }
}
