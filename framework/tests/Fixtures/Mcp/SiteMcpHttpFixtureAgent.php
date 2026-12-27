<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Mcp\McpCaller;
use Hilos\Mcp\Site\AbstractSiteMcpAgent;
use Hilos\Socket\Http\DTO\HttpRequestDTO;

/** Production HTTP handling with a PHP entry for an already established caller. */
final class SiteMcpHttpFixtureAgent extends AbstractSiteMcpAgent
{
    public int $nowMs = 5_000;

    public function answerFor(HttpRequestDTO $request, McpCaller $caller): void
    {
        $this->handleMcpHttpRequest($request, $caller);
    }

    protected function monotonicTimeMs(): int
    {
        return $this->nowMs;
    }
}
