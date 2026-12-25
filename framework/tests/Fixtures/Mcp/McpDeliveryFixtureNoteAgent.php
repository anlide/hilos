<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

/** Executor of the operation a person reaches only through a runner. */
final class McpDeliveryFixtureNoteAgent extends McpDeliveryFixtureExecutor
{
    public const string AGENT_TYPE = 'fixture_note_agent';
}
