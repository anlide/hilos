<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/** Master's side of {@see McpDeliveryFixtureQuoteAgent}. */
final class McpDeliveryFixtureQuoteAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = McpDeliveryFixtureQuoteAgent::AGENT_TYPE;

    /** @return bool False: the executor may share its worker */
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
