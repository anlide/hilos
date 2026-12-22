<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Logs;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Logs\AbstractHilosLogsViewPage;

/** Concrete Hilos logs viewer page for the hilos-website demo. */
final class LogsViewPage extends AbstractHilosLogsViewPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_LOGS;
}
