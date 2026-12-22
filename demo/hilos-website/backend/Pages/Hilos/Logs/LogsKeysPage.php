<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Logs;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Logs\AbstractHilosLogsKeysPage;

/** Concrete Hilos logs by key list page for the hilos-website demo. */
final class LogsKeysPage extends AbstractHilosLogsKeysPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_LOGS;
}
