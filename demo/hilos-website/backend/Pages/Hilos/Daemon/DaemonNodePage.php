<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Daemon;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Daemon\AbstractHilosDaemonNodeOverviewPage;

/** Binds the framework node overview page to the website page agent. */
final class DaemonNodePage extends AbstractHilosDaemonNodeOverviewPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_DAEMON;
}
