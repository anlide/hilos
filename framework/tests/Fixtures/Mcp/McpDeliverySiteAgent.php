<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Closure;
use Hilos\Mcp\Exception\McpCallRefusedException;
use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationCatalog;
use Hilos\Mcp\McpOutcome;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpRpcReply;
use Hilos\Mcp\Protocol\McpRpcRequest;
use Hilos\Mcp\Site\AbstractSiteMcpAgent;
use Hilos\Mcp\Site\McpCallContext;
use Hilos\Mcp\Site\McpOperationReplyFormatter;
use Hilos\Socket\Http\DTO\HttpRequestDTO;

/**
 * Site MCP server that serves tools/call, so a test reaches the real way to the executors over HTTP.
 *
 * A tool is an operation called by its own name, or one of run_read, run_change and run_delete with the
 * arguments "operation" and "arguments" of the operation to run. A runner without an operation is refused
 * here, and find_operation is answered here once a test gives it a search.
 */
final class McpDeliverySiteAgent extends AbstractSiteMcpAgent
{
    /** Who every client is, or null for a guest of the site */
    public ?McpCaller $caller = null;

    /** Moment the clock of the server shows, or null while it goes by itself */
    public ?int $nowMs = null;

    /** Writer of the answers, or null for the usual one */
    public ?McpOperationReplyFormatter $formatter = null;

    /** Visit every call belongs to, or null for none */
    public ?string $visitId = null;

    /** @var ?Closure(McpOperationCatalog, McpCaller, array<string, mixed>): string Search of find_operation, or null while it has none */
    public ?Closure $search = null;

    /**
     * @param HttpRequestDTO $data Parked POST
     * @param string $source Signal source
     * @param string $name Signal name, the method and the path
     */
    public function onSignalHttpRequest(HttpRequestDTO $data, string $source, string $name): void
    {
        $receivedAtMs = $this->monotonicTimeMs();
        try {
            $request = McpRpcRequest::fromHttp($data);
        } catch (McpRpcRefusedException $refusal) {
            $this->replyToHttpRequest(McpRpcReply::refusal($data, $refusal));

            return;
        }
        if (!$request instanceof McpRpcRequest || $request->method !== McpRpcMethod::TOOLS_CALL) {
            parent::onSignalHttpRequest($data, $source, $name);

            return;
        }

        // Read again from the body: admission takes nested objects as maps.
        $params = json_decode($data->body, true, flags: JSON_THROW_ON_ERROR)['params'];
        $tool = $params['name'];
        $arguments = $params['arguments'] ?? [];
        $runLevel = match ($tool) {
            'run_read' => McpLevel::READ,
            'run_change' => McpLevel::CHANGE,
            'run_delete' => McpLevel::DELETE,
            default => null,
        };
        $caller = $this->caller ?? McpCaller::guest(McpAddress::SITE);
        $formatter = $this->formatter ?? new McpDeliveryFixtureFormatter();
        $context = McpCallContext::fromRequest($request, $receivedAtMs, $this->visitId);

        $search = $tool === 'find_operation' ? $this->search : null;
        $work = match (true) {
            $search !== null => static fn (McpOperationCatalog $catalog): string => $search($catalog, $caller, $arguments),
            $runLevel !== null && !is_string($arguments['operation'] ?? null) => static fn (): string => throw new McpCallRefusedException(
                McpOutcome::INVALID_PARAMETERS,
                ['Parameter "operation" is required.'],
            ),
            default => null,
        };
        if ($work !== null) {
            $this->answerMcpCallLocally($data, $request->id, $caller, $tool, $formatter, $context, $work);

            return;
        }
        $this->dispatchMcpOperation(
            $data,
            $request->id,
            $caller,
            $runLevel === null ? $tool : $arguments['operation'],
            $runLevel === null ? $arguments : $arguments['arguments'],
            $runLevel,
            $formatter,
            $context,
        );
    }

    /** @return int Moment set by the test, otherwise the real one */
    protected function monotonicTimeMs(): int
    {
        return $this->nowMs ?? parent::monotonicTimeMs();
    }
}
