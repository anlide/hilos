<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

/**
 * One operation call that waits for its executor: whom to answer, who may answer and until when.
 *
 * Neither the request body nor the arguments nor the connection is kept.
 */
final class McpPendingOperation
{
    /** Number of the send that carries the call, or null until the call is queued */
    public ?int $sendId = null;

    /**
     * @param string $correlationId Id the HTTP request is parked under
     * @param ?string $originNodeId Node that holds the connection, or null off a cluster
     * @param string|int $rpcId JSON-RPC id in the type the client sent it
     * @param string $operation Exact name of the operation
     * @param string $expectedSender Only sender whose reply ends the call
     * @param McpOperationReplyFormatter $formatter Writer of the client's answer
     * @param McpCallObservation $observation Observation to finish when the call ends
     * @param int $expiresAtMs First moment of the monotonic clock at which the call has waited too long
     */
    public function __construct(
        public readonly string $correlationId,
        public readonly ?string $originNodeId,
        public readonly string|int $rpcId,
        public readonly string $operation,
        public readonly string $expectedSender,
        public readonly McpOperationReplyFormatter $formatter,
        public readonly McpCallObservation $observation,
        public readonly int $expiresAtMs,
    ) {
    }
}
