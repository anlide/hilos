<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Core\Agent\Daemon\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/** Daemon proxy for the Logs section agent. */
final class DemoHilosLogsAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_LOGS;

    /**
     * Gives the Logs section agent a dedicated monopolistic worker.
     *
     * @return bool True for the section's dedicated worker
     */
    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}
