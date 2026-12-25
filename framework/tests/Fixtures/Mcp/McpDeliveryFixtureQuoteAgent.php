<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

/** Executor of the operation a guest calls by its own name. */
final class McpDeliveryFixtureQuoteAgent extends McpDeliveryFixtureExecutor
{
    public const string AGENT_TYPE = 'fixture_quote_agent';
}
