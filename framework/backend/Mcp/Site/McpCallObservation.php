<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Hilos\Core\Analytics\AnalyticsMcpCall;
use Hilos\Core\Analytics\AnalyticsMcpOutcome;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationDefinition;
use Hilos\Mcp\McpOperationErrorMask;
use Hilos\Mcp\McpOperationReplyStatus;
use Hilos\Utils\Logger;
use Throwable;

/**
 * Reports one recognized call of the Site MCP server to analytics, exactly once.
 *
 * It keeps only what the fact needs, never the request, the arguments or the answer. A failure of
 * analytics stays here: neither the client's answer nor the operation depends on it.
 */
final class McpCallObservation
{
    private bool $isFinished = false;

    /**
     * @param int $receivedAtMs Moment the server received the call, by its own monotonic clock
     * @param ?string $clientName Name the client gave itself, or null
     * @param ?string $visitId Id of the visit, or null
     * @param ?int $userId Person the server established, or null for a guest
     * @param ?string $operation Declared name of the operation, or null when the call reached none
     * @param ?McpLevel $level Declared level of that operation, or null together with its name
     */
    private function __construct(
        private readonly int $receivedAtMs,
        private readonly ?string $clientName,
        private readonly ?string $visitId,
        private readonly ?int $userId,
        private readonly ?string $operation,
        private readonly ?McpLevel $level,
    ) {
    }

    /**
     * An operation the site does not offer is reported like a missing one: without its name and level.
     *
     * @param McpCallContext $context When and from which client the call came
     * @param McpCaller $caller Caller established by the server
     * @param ?McpOperationDefinition $target Declared operation the call is about, or null when there is none
     * @return self Observation of this call
     */
    public static function begin(McpCallContext $context, McpCaller $caller, ?McpOperationDefinition $target): self
    {
        $offered = $target?->isOfferedAt(McpAddress::SITE) === true ? $target : null;

        return new self(
            $context->receivedAtMs,
            $context->clientName,
            $context->visitId,
            $caller->userId,
            $offered?->name,
            $offered?->level,
        );
    }

    /**
     * @param McpOperationReplySignalData $reply How the call ended for its client
     * @return AnalyticsMcpOutcome The same end as analytics counts it
     */
    public static function outcomeOf(McpOperationReplySignalData $reply): AnalyticsMcpOutcome
    {
        return match ($reply->status) {
            McpOperationReplyStatus::OK => AnalyticsMcpOutcome::OK,
            McpOperationReplyStatus::REFUSED => AnalyticsMcpOutcome::from($reply->outcome->value),
            McpOperationReplyStatus::NOT_DELIVERED, McpOperationReplyStatus::UNKNOWN => AnalyticsMcpOutcome::ERROR,
        };
    }

    /**
     * Sends the fact; the second and every later end of the same call sends nothing.
     *
     * @param AnalyticsMcpOutcome $outcome How the call ended
     * @param int $finishedAtMs Moment its answer was ready, by the same clock as its receipt
     */
    public function finish(AnalyticsMcpOutcome $outcome, int $finishedAtMs): void
    {
        if ($this->isFinished) {
            return;
        }
        $this->isFinished = true;

        $call = new AnalyticsMcpCall(
            $this->operation,
            $this->level,
            $outcome,
            max(0, $finishedAtMs - $this->receivedAtMs),
            $this->clientName,
            McpAddress::SITE,
            $this->visitId,
            $this->userId,
        );
        try {
            McpOperationErrorMask::run(null, static fn () => Hilos::$ac?->logMcpCall($call));
        } catch (Throwable $failure) {
            Logger::error('An MCP call was not reported to analytics: ' . $failure::class);
        }
    }
}
