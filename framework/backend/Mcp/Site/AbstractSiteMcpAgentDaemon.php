<?php

declare(strict_types=1);

namespace Hilos\Mcp\Site;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/**
 * Daemon proxy of the Site MCP server.
 *
 * A project subclasses it alongside a concrete {@see AbstractSiteMcpAgent} and registers both
 * under {@see HilosAgentType::HILOS_SITE_MCP}.
 */
abstract class AbstractSiteMcpAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_SITE_MCP;

    /** @return bool False: the server owns no data, so it may share its worker */
    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}
