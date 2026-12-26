<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Pages\Hilos\Maintenance;

use Demo\HilosWebsite\Constants\AgentType;
use Hilos\Pages\Maintenance\AbstractHilosMaintenanceNodesPage;

/** Binds the framework Maintenance Nodes page to the website index agent. */
final class MaintenanceNodesPage extends AbstractHilosMaintenanceNodesPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;
}
