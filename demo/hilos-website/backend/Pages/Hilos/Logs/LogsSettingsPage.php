<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Logs;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Logs\AbstractHilosLogsSettingsPage;

/** Concrete Hilos logging modes page for the hilos-website demo. */
final class LogsSettingsPage extends AbstractHilosLogsSettingsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_LOGS;
}
