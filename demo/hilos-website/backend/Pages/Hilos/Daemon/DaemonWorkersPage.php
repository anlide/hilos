<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Daemon;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Daemon\AbstractHilosDaemonWorkersPage;

/** Binds the framework Daemon workers page to the website page agent. */
final class DaemonWorkersPage extends AbstractHilosDaemonWorkersPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_DAEMON;
}
