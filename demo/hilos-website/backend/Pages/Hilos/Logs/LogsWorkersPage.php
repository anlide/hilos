<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Logs;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Logs\AbstractHilosLogsWorkersPage;

/** Concrete Hilos logs by worker list page for the hilos-website demo. */
final class LogsWorkersPage extends AbstractHilosLogsWorkersPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_LOGS;
}
