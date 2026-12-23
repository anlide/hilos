<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Daemon;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Daemon\AbstractHilosDaemonWebsocketsPage;

/** Binds the framework Daemon WebSockets page to the website page agent. */
final class DaemonWebsocketsPage extends AbstractHilosDaemonWebsocketsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_DAEMON;
}
