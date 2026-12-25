<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Mcp\Exception\McpRpcRefusedException;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpCaller;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\Protocol\McpRpcMethod;
use Hilos\Mcp\Protocol\McpRpcReply;
use Hilos\Mcp\Protocol\McpRpcRequest;
use Hilos\Mcp\Site\AbstractSiteMcpAgent;
use Hilos\Mcp\Site\McpOperationReplyFormatter;
use Hilos\Socket\Http\DTO\HttpRequestDTO;

/**
 * Site MCP server that serves tools/call, so a test reaches the real way to the executors over HTTP.
 *
 * A tool is an operation called by its own name, or one of run_read, run_change and run_delete with the
 * arguments "operation" and "arguments" of the operation to run.
 */
final class McpDeliverySiteAgent extends AbstractSiteMcpAgent
{
    /** Who every client is, or null for a guest of the site */
    public ?McpCaller $caller = null;

    /** Moment the clock of the server shows, or null while it goes by itself */
    public ?int $nowMs = null;

    /** Writer of the answers, or null for the usual one */
    public ?McpOperationReplyFormatter $formatter = null;

    /**
     * @param HttpRequestDTO $data Parked POST
     * @param string $source Signal source
     * @param string $name Signal name, the method and the path
     */
    public function onSignalHttpRequest(HttpRequestDTO $data, string $source, string $name): void
    {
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
        $this->dispatchMcpOperation(
            $data,
            $request->id,
            $this->caller ?? McpCaller::guest(McpAddress::SITE),
            $runLevel === null ? $tool : $arguments['operation'],
            $runLevel === null ? $arguments : $arguments['arguments'],
            $runLevel,
            $this->formatter ?? new McpDeliveryFixtureFormatter(),
        );
    }

    /** @return int Moment set by the test, otherwise the real one */
    protected function monotonicTimeMs(): int
    {
        return $this->nowMs ?? parent::monotonicTimeMs();
    }
}
