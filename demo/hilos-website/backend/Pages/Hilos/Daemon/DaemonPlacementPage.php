<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Daemon;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Daemon\AbstractHilosDaemonPlacementPage;

/** Binds the framework Daemon placement page to the website page agent. */
final class DaemonPlacementPage extends AbstractHilosDaemonPlacementPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_DAEMON;
}
