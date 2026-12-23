<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Daemon;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Daemon\AbstractHilosDaemonCronPage;

/** Binds the framework Daemon cron page to the website page agent. */
final class DaemonCronPage extends AbstractHilosDaemonCronPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_DAEMON;
}
