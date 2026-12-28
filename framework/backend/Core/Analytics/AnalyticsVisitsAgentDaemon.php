<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

use Hilos\Constants\HilosAgentType;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;

/** Daemon proxy for the policy-placed visits writer. */
final class AnalyticsVisitsAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_ANALYTICS_VISITS;

    /** @return bool The visit writer has its own worker for database work */
    public function requiresMonopolisticProcess(): bool
    {
        return true;
    }
}
