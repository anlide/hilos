<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;

/**
 * The one fact about a recognized MCP call.
 *
 * What the client sent and what it was answered are not here. Each unknown detail is null on its own.
 */
final readonly class AnalyticsMcpCall
{
    /**
     * @param ?string $operation Declared name of the operation, or null when the call reached none
     * @param ?McpLevel $level Declared level of that operation, or null together with its name
     * @param AnalyticsMcpOutcome $outcome How the call ended
     * @param int $durationMs Milliseconds from the receipt of the call to its end, not negative
     * @param ?string $clientName Name the client gave itself in this very call, or null
     * @param McpAddress $address Address the call was made at, a single one
     * @param ?string $visitId Id of the visit set by the server, or null
     * @param ?int $userId Person the server established, or null for a guest
     */
    public function __construct(
        public ?string $operation,
        public ?McpLevel $level,
        public AnalyticsMcpOutcome $outcome,
        public int $durationMs,
        public ?string $clientName,
        public McpAddress $address,
        public ?string $visitId,
        public ?int $userId,
    ) {
    }
}
