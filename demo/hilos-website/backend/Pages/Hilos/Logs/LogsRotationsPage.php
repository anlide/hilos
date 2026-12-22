<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Logs;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Logs\AbstractHilosLogsRotationsPage;

/** Concrete Hilos logs rotation history page for the hilos-website demo. */
final class LogsRotationsPage extends AbstractHilosLogsRotationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_LOGS;
}
